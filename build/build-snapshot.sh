#!/usr/bin/env bash
# This file is part of Moodle - http://moodle.org/
#
# Moodle is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# Moodle is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with Moodle.  If not, see <http://www.gnu.org/licenses/>.
#
# Builds a new mchef site from a profile, scrubs it, and writes the snapshot to <output-dir> with its record.
#
# build/build-snapshot.sh <profile> <playground-tag> <output-dir>
#
# - <profile> is a folder in build/profiles/, such as coursework-demo. It sets what goes in the snapshot.
# - <playground-tag> is the ucl-isd/moodle-playground release tag to build with, such as ucl-v1.
# - <output-dir> is the top of a snapshots repo checkout, or an empty folder.
# - The build writes data/<slug>/<moodle branch>/<moodle release>/<plugin version>/ in <output-dir>. That folder must not exist yet.
# - The build adds an entry for that folder to index.json in <output-dir>. index.json is created if it is missing.
# - The build needs git, docker, unshare, composer, python3, zip, openssl, timeout, ss and PHP 8.1 to 8.3 with pdo_sqlite, zip
#   and openssl. Set PHP to use a PHP that is not on the path.
# - The build exits 0 on success. It exits 1 when an argument, a tool, the recipe, a leftover site or an existing version
#   folder stops it before the site is built. It exits 2 on any other failure.
#
# Copyright and licence: 2026 onwards University College London, GNU GPL v3 or later.

set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PHP="${PHP:-php}"
# mchef asks the user to accept its terms unless MCHEF_I_ACCEPT_TERMS is 1.
export MCHEF_I_ACCEPT_TERMS=1
# Xdebug prints the value of every function argument in a warning. Some of them are passwords and keys.
export XDEBUG_MODE=off

MCHEF_REPO='https://github.com/ucl-isd/mchef.git'
MCHEF_COMMIT='0059cf067e4c4f8f775954bdef17596390bdae0b'
PLAYGROUND_REPO='https://github.com/ucl-isd/moodle-playground.git'
MAX_ZIP_BYTES=52428800
MCHEF_SECONDS=1800

# Prints what the build is doing before each step.
step() {
    current_step="$1"
    echo "build-snapshot: $1"
}

# Prints a message to stderr and exits with the given code. The code defaults to 2.
die() {
    echo "build-snapshot: $1" >&2
    exit "${2:-2}"
}

# Print a message to stderr and go on.
warn() {
    echo "build-snapshot: $1" >&2
}

# Run mchef with the home folder of the build, no input, and a time limit.
run_mchef() {
    local status=0
    HOME="$work_dir/home" DOCKER_CONFIG="$docker_config" \
        timeout "$MCHEF_SECONDS" "$PHP" "$work_dir/mchef/mchef.php" "$@" < /dev/null || status=$?
    # timeout exits 124 when it stops mchef.
    if [[ "$status" -eq 124 ]]; then
        die "mchef ran longer than MCHEF_SECONDS, $MCHEF_SECONDS seconds"
    fi
    return "$status"
}

# Check the arguments and tools before anything is built.
if [[ $# -ne 3 ]]; then
    die 'needs three arguments, <profile> <playground-tag> <output-dir>' 1
fi
profile_name="$1"
playground_tag="$2"
output_dir="$3"
profile_dir="$SCRIPT_DIR/profiles/$profile_name"
if [[ ! "$profile_name" =~ ^[a-z0-9-]+$ || ! -f "$profile_dir/profile.sh" ]]; then
    die "$profile_dir is not a profile with a profile.sh" 1
fi
if [[ ! "$playground_tag" =~ ^[A-Za-z0-9_.-]+$ ]]; then
    die "$playground_tag is not a release tag such as ucl-v1" 1
fi
if [[ ! -d "$output_dir" ]]; then
    die "$output_dir does not exist" 1
fi
output_dir="$(cd "$output_dir" && pwd)"

source "$profile_dir/profile.sh"
recipe="$profile_dir/recipe.mrecipe.json"
# PHP reads the recipe once and checks each value.
# A missing value stops the build with the path of the recipe.
# PHP warnings go to stderr. They cannot end up in a value.
# The version folder takes the version of the plugin from the moodle-<VERSION_PLUGIN> repo.
recipe_values="$("$PHP" -d display_errors=stderr -r '
    $recipe = json_decode((string)file_get_contents($argv[1]));
    if (!is_object($recipe)) {
        fwrite(STDERR, "build-snapshot: $argv[1] is not valid JSON\n");
        exit(1);
    }
    foreach (["containerPrefix", "port", "moodleTag"] as $name) {
        if (!isset($recipe->$name) || (string)$recipe->$name == "") {
            fwrite(STDERR, "build-snapshot: $argv[1] has no $name\n");
            exit(1);
        }
    }
    $repo = "";
    $ref = "";
    if (isset($recipe->plugins) && is_array($recipe->plugins)) {
        foreach ($recipe->plugins as $plugin) {
            if (isset($plugin->repo, $plugin->branch) && preg_match("~/moodle-$argv[2](\.git)?$~", $plugin->repo)) {
                $repo = $plugin->repo;
                $ref = $plugin->branch;
            }
        }
    }
    if ($repo == "") {
        fwrite(STDERR, "build-snapshot: $argv[1] has no plugin from a moodle-$argv[2] repo\n");
        exit(1);
    }
    echo implode("\t", [$recipe->containerPrefix, $recipe->port, $recipe->moodleTag, $repo, $ref]);
' "$recipe" "$VERSION_PLUGIN")"
IFS=$'\t' read -r instance site_port moodle_tag version_plugin_repo version_plugin_ref <<< "$recipe_values"
for tool in git docker unshare composer python3 zip openssl timeout ss; do
    if ! command -v "$tool" > /dev/null; then
        die "$tool is not installed" 1
    fi
done
# generate-install-snapshot.sh and the scrub run moodle 4.5 with this PHP. moodle 4.5 runs on PHP 8.1 to 8.3.
php_version="$("$PHP" -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
if [[ ! "$php_version" =~ ^8\.[123]$ ]]; then
    die "$PHP is PHP $php_version. moodle 4.5 runs on PHP 8.1 to 8.3" 1
fi
php_modules="$("$PHP" -m)"
for extension in pdo_sqlite zip openssl; do
    if ! grep -qx "$extension" <<< "$php_modules"; then
        die "$PHP does not have the $extension extension" 1
    fi
done
if ! unshare -rn true; then
    die 'unshare cannot start a command without network access' 1
fi
# mchef stops with exit 0 and no site when the port is taken. Any program can take it, not only docker.
if [[ -n "$(ss -ltnH "sport = :$site_port")" ]]; then
    die "port $site_port is in use. The $instance site needs it" 1
fi
# A killed build leaves its containers and volumes. mchef destroy leaves the volumes and can delete another site.
leftover_containers="$(docker ps --all --format '{{.Names}}' --filter "name=^$instance-(moodle|db)\$" | tr '\n' ' ')"
leftover_volumes="$(docker volume ls --format '{{.Name}}' --filter "name=^mc-${instance}_" | tr '\n' ' ')"
if [[ -n "$leftover_containers$leftover_volumes" ]]; then
    leftover="$leftover_containers$leftover_volumes"
    die "$instance is left from an earlier build as ${leftover% }. Remove the containers with docker rm -f, then the volumes \
with docker volume rm. docker volume ls --filter dangling=true lists the database volume of the build" 1
fi
if declare -F check_profile > /dev/null; then
    check_profile
fi
# buildCommit in snapshot.json ends in -modified when build/ has uncommitted changes.
build_commit="$(git -C "$SCRIPT_DIR" rev-parse HEAD)"
if [[ -n "$(git -C "$SCRIPT_DIR" status --porcelain -- .)" ]]; then
    build_commit="$build_commit-modified"
fi

# Remove the mchef site, its volumes and image, and the temporary folder when the script ends, whether it passes or fails.
# Move a version folder from a failed build out of the output folder, and put index.json back.
cleanup() {
    # Run every step of the clean-up, even after one fails.
    set +e
    trap - ERR
    if [[ -n "${site_started:-}" ]]; then
        # mchef destroy removes the containers first and then finds no volumes to remove.
        # The volumes and image of the site are listed before it runs and removed after.
        docker inspect --format '{{range .Mounts}}{{if eq .Type "volume"}}{{println .Name}}{{end}}{{end}}' \
            "$instance-moodle" "$instance-db" > "$work_dir/site-volumes.txt" 2> /dev/null || true
        docker inspect --format '{{.Image}}' "$instance-moodle" > "$work_dir/site-image.txt" 2> /dev/null || true
        (cd "$work_dir/site" && echo yes | HOME="$work_dir/home" DOCKER_CONFIG="$docker_config" \
            "$PHP" "$work_dir/mchef/mchef.php" destroy "$instance" > /dev/null) || warn "mchef destroy of $instance failed"
        xargs --no-run-if-empty docker volume rm < "$work_dir/site-volumes.txt" > /dev/null \
            || warn "volumes of $instance are left: $(tr '\n' ' ' < "$work_dir/site-volumes.txt")"
        xargs --no-run-if-empty docker image rm < "$work_dir/site-image.txt" > /dev/null \
            || warn "the image of $instance is left: $(cat "$work_dir/site-image.txt")"
    fi
    if [[ -n "${version_dir_started:-}" && -z "${build_finished:-}" ]]; then
        failed_dir="${TMPDIR:-/tmp}/build-snapshot-failed-$(date +%Y%m%d-%H%M%S)"
        if mv "$version_dir" "$failed_dir"; then
            warn "the failed version folder is in $failed_dir"
        else
            warn "$version_dir is left from the failed build"
        fi
        # Remove the empty folders above the version folder, up to data/ in the output folder.
        (cd "$output_dir" && rmdir --parents --ignore-fail-on-non-empty "data/$SNAPSHOT_SLUG/$MOODLE_BRANCH/$moodle_release") \
            || warn "empty folders are left in $output_dir/data"
        if [[ -f "$work_dir/index.json.before" ]]; then
            cp "$work_dir/index.json.before" "$output_dir/index.json" || warn "$output_dir/index.json could not be put back"
        else
            rm -f "$output_dir/index.json"
        fi
        rm -f "$output_dir/index.json.tmp"
    fi
    rm -rf "$work_dir" || warn "$work_dir is left. It has the unscrubbed export of the site"
}
work_dir="$(mktemp -d)"
mkdir "$work_dir/home"
# Keep the docker settings and sign in of the person who runs the build.
docker_config="${DOCKER_CONFIG:-$HOME/.docker}"
trap cleanup EXIT
# Stop with exit 2 and the name of the step when a command fails from here on.
trap 'if [[ "$BASHPID" == "$$" ]]; then die "failed while ${current_step:-starting the build}"; fi' ERR

# Read the version of VERSION_PLUGIN at its recipe ref, and stop if that version folder exists.
step "reading the $VERSION_PLUGIN version at $version_plugin_ref"
# Stop if the plugin repo has both a branch and a tag called the ref.
if git ls-remote --exit-code --heads "$version_plugin_repo" "$version_plugin_ref" > /dev/null \
    && git ls-remote --exit-code --tags "$version_plugin_repo" "$version_plugin_ref" > /dev/null; then
    die "$version_plugin_repo has a branch and a tag called $version_plugin_ref" 1
fi
git -c advice.detachedHead=false clone --quiet --depth 1 --branch "$version_plugin_ref" "$version_plugin_repo" \
    "$work_dir/version-plugin"
plugin_version="$(sed -n 's/^\$plugin->version *= *\([0-9.]*\);.*/\1/p' "$work_dir/version-plugin/version.php")"
if [[ -z "$plugin_version" ]]; then
    die "$version_plugin_repo at $version_plugin_ref has no \$plugin->version in version.php" 1
fi
if [[ ! "$plugin_version" =~ ^[0-9]+$ ]]; then
    die "$version_plugin_repo at $version_plugin_ref has version $plugin_version, not a whole number" 1
fi
if [[ ! "$moodle_tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    die "$recipe has moodleTag $moodle_tag, not a moodle release tag such as v4.5.16" 1
fi
moodle_release="${moodle_tag#v}"
record_path="data/$SNAPSHOT_SLUG/$MOODLE_BRANCH/$moodle_release/$plugin_version/snapshot.json"
version_dir="$output_dir/${record_path%/snapshot.json}"
if [[ -e "$version_dir" ]]; then
    die "$version_dir already exists" 1
fi
if [[ -f "$output_dir/index.json" ]] && grep -qF "\"$record_path\"" "$output_dir/index.json"; then
    die "$output_dir/index.json already has $record_path" 1
fi

step "cloning mchef at $MCHEF_COMMIT"
git clone --quiet "$MCHEF_REPO" "$work_dir/mchef"
git -C "$work_dir/mchef" checkout --quiet "$MCHEF_COMMIT"
"$PHP" "$(command -v composer)" install --working-dir="$work_dir/mchef" --no-dev --quiet

# Fetch the playground release by its tag, and stop if no such tag exists.
step "fetching the playground tag $playground_tag"
git init --quiet "$work_dir/playground"
if ! git -C "$work_dir/playground" fetch --quiet --depth 1 "$PLAYGROUND_REPO" "refs/tags/$playground_tag"; then
    die "$playground_tag is not a tag in $PLAYGROUND_REPO" 1
fi
git -C "$work_dir/playground" -c advice.detachedHead=false checkout --quiet FETCH_HEAD
playground_commit="$(git -C "$work_dir/playground" rev-parse HEAD)"
# Stop unless moodleTag in the recipe is the moodle release the playground was built from.
release_ref="$(grep -m1 'MOODLE_REF:' "$work_dir/playground/.github/workflows/ucl-release.yml" | awk '{print $2}' || true)"
if [[ "$release_ref" != "$moodle_tag" ]]; then
    die "$recipe has moodleTag $moodle_tag, but $playground_tag was built from moodle $release_ref" 1
fi

step "building the site as $instance"
container="$instance-moodle"
moodle_path='/var/www/html/moodle'
mkdir "$work_dir/site"
# Copy the recipe into the site folder with a random database password and admin password.
"$PHP" -d display_errors=stderr -r '
    $recipe = json_decode((string)file_get_contents($argv[1]));
    $recipe->dbPassword = $argv[2];
    $recipe->adminPassword = $argv[3];
    file_put_contents($argv[4], json_encode($recipe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$recipe" "$(openssl rand -hex 16)" "$(openssl rand -hex 16)" "$work_dir/site/recipe.mrecipe.json"
site_started=1
(cd "$work_dir/site" && run_mchef recipe.mrecipe.json)
# Stop unless the moodle container runs and moodle finished installing.
if [[ "$(docker inspect --format '{{.State.Running}}' "$container" 2> /dev/null || true)" != 'true' ]]; then
    die "$container is not running after mchef. Check the mchef output above"
fi
if [[ "$(docker exec "$container" php "$moodle_path/admin/cli/cfg.php" --name=rolesactive || true)" != '1' ]]; then
    die "moodle in $container did not finish installing. Check the mchef output above"
fi
# Print the PHP and MySQL images the site was built from, with their digests.
php_image="$(grep -m1 '^FROM ' "$work_dir/site/.mchef/docker/Dockerfile" | awk '{print $2}')"
db_image="$(docker inspect --format '{{.Config.Image}}' "$instance-db")"
docker image inspect --format '{{index .RepoTags 0}} {{index .RepoDigests 0}}' "$db_image"
if ! docker image inspect --format '{{index .RepoTags 0}} {{index .RepoDigests 0}}' "$php_image" 2> /dev/null; then
    warn "$php_image is not stored by name. The image build above shows its digest"
fi

# MOODLE_COMMIT in ucl-release.yml is the moodle commit the playground release was built with.
# Stop if the site runs a different moodle commit.
step "checking the moodle commit"
release_commit="$(grep -m1 'MOODLE_COMMIT:' "$work_dir/playground/.github/workflows/ucl-release.yml" | awk '{print $2}' || true)"
if [[ -z "$release_commit" ]]; then
    die "$playground_tag has no MOODLE_COMMIT in .github/workflows/ucl-release.yml"
fi
moodle_commit="$(docker exec "$container" git -C "$moodle_path" rev-parse HEAD)"
if [[ "$moodle_commit" != "$release_commit" ]]; then
    die "moodle in $container is at $moodle_commit, but $playground_tag was built with $release_commit"
fi
# Stop unless the site runs the same commit of VERSION_PLUGIN that the version was read from.
plugin_commit="$(git -C "$work_dir/version-plugin" rev-parse HEAD)"
site_plugin_commit="$(git -C "$work_dir/site/moodle/$VERSION_PLUGIN_PATH" rev-parse HEAD)"
if [[ "$site_plugin_commit" != "$plugin_commit" ]]; then
    die "$VERSION_PLUGIN in $container is at $site_plugin_commit, but its version was read at $plugin_commit"
fi

# Run the setup of the profile, if it has one.
setup_options=()
if [[ -f "$profile_dir/setup.sh" ]]; then
    source "$profile_dir/setup.sh"
fi

# mchef installs moodle as mchef-MOODLE. Every PR preview shows that name in the page header.
# The build sets the names the playground uses, Moodle Playground and Playground.
step "setting the site name"
docker exec "$container" php -r '
    define("CLI_SCRIPT", true);
    require($argv[1] . "/config.php");
    $DB->set_field("course", "fullname", "Moodle Playground", ["id" => SITEID]);
    $DB->set_field("course", "shortname", "Playground", ["id" => SITEID]);
    set_config("noreplyaddress", "noreply@localhost");
    set_config("chat_serverhost", "");
' "$moodle_path"

step "exporting the site database to SQLite"
run_mchef database \
    --export-sqlite="$work_dir/export.sq3" \
    --playground="$work_dir/playground" \
    "$instance"

# generate-install-snapshot.sh and the scrub both load moodle from this patched copy of the site code.
step "copying the moodle code out of $container"
docker exec "$container" cp -R "$moodle_path" /tmp/snapshot-moodle
docker cp --quiet "$container:/tmp/snapshot-moodle" "$work_dir/moodle"
# config-local.php is only there when the recipe sets configFile.
rm -f "$work_dir/moodle/config.php" "$work_dir/moodle/config-local.php"
step "patching the moodle copy with the playground scripts"
unshare -rn "$work_dir/playground/scripts/patch-moodle-source.sh" "$work_dir/moodle" "$MOODLE_BRANCH"

# A playground release without PREBUILT_DB_PATH ignores the export and installs an empty site.
step "preparing the export with the playground generate-install-snapshot.sh"
install_snapshot_script="$work_dir/playground/scripts/generate-install-snapshot.sh"
if ! grep -q 'PREBUILT_DB_PATH' "$install_snapshot_script"; then
    die "$install_snapshot_script has no PREBUILT_DB_PATH. $playground_tag cannot prepare an exported database"
fi
# The export has the real passwords and keys of the site. generate-install-snapshot.sh runs without network access.
env -i \
    PATH="$PATH" \
    HOME="$work_dir/home" \
    TMPDIR="$work_dir" \
    XDEBUG_MODE=off \
    PHP_BIN="$PHP" \
    PREBUILT_DB_PATH="$work_dir/export.sq3" \
    unshare -rn "$install_snapshot_script" "$work_dir/moodle" "$work_dir/install-snapshot" 2>&1 \
    | tee "$work_dir/install-snapshot.log"
if ! grep -q 'Using pre-built database' "$work_dir/install-snapshot.log"; then
    die "$install_snapshot_script did not print Using pre-built database"
fi

# install.sq3 has the real passwords and keys of the site. The scrub runs without network access.
# unshare -rn cuts the network only. It is not a sandbox.
step "scrubbing the database"
env -i PATH="$PATH" HOME="$work_dir/home" TMPDIR="$work_dir" XDEBUG_MODE=off \
    unshare -rn "$PHP" -d zend.exception_ignore_args=1 "$SCRIPT_DIR/scrub-snapshot.php" \
    "$work_dir/moodle" \
    "$work_dir/install-snapshot/install.sq3" \
    "$work_dir/scrubbed.sq3"

# Stop if the scrubbed file still has an old salt or LTI private key from the export.
step "checking the old secrets are gone"
"$PHP" -d display_errors=stderr -r '
    $export = new PDO("sqlite:" . $argv[1], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $bytes = file_get_contents($argv[2]);
    $settings = [
        ["core", "calendar_exportsalt"],
        ["core", "badges_badgesalt"],
        ["mod_lti", "privatekey"],
        ["enrol_lti", "lti_13_privatekey"],
    ];
    $found = [];
    foreach ($settings as [$plugin, $name]) {
        if ($plugin == "core") {
            $query = $export->prepare("SELECT value FROM mdl_config WHERE name = ?");
            $query->execute([$name]);
        } else {
            $query = $export->prepare("SELECT value FROM mdl_config_plugins WHERE plugin = ? AND name = ?");
            $query->execute([$plugin, $name]);
        }
        $value = (string)$query->fetchColumn();
        // Stop if the export has no value to search for. A short value can match by chance.
        if (strlen($value) < 16) {
            fwrite(STDERR, "build-snapshot: $argv[1] has no $plugin/$name of 16 bytes or more to search for\n");
            exit(2);
        }
        // Search a long value by 32 bytes from its middle. SQLite can split a long value across pages.
        $needle = $value;
        if (strlen($value) > 64) {
            $needle = substr($value, intdiv(strlen($value), 2), 32);
        }
        if (str_contains($bytes, $needle)) {
            $found[] = "$plugin/$name";
        }
    }
    if ($found) {
        fwrite(STDERR, "build-snapshot: $argv[2] still has the old value of " . implode(", ", $found) . "\n");
        exit(2);
    }
' "$work_dir/export.sq3" "$work_dir/scrubbed.sq3"

step "exporting the files the scrubbed database uses"
run_mchef database \
    --export-files="$work_dir/files.zip" \
    --files-from="$work_dir/scrubbed.sq3" \
    "$instance"
# Stop if files.zip is over 50 MB. The playground resource loader, src/blueprint/resources.js, stops at 50 MB.
zip_bytes="$(stat --format=%s "$work_dir/files.zip")"
if [[ "$zip_bytes" -gt "$MAX_ZIP_BYTES" ]]; then
    die "files.zip is $zip_bytes bytes, over the 50 MB the playground downloads from one zip"
fi

step "writing $version_dir"
# A failed build puts index.json back as it was. Without one before, it is removed.
if [[ -f "$output_dir/index.json" ]]; then
    cp "$output_dir/index.json" "$work_dir/index.json.before"
fi
mkdir -p "$(dirname "$version_dir")"
mkdir "$version_dir"
version_dir_started=1
cp "$work_dir/scrubbed.sq3" "$version_dir/db.sq3"
cp "$work_dir/files.zip" "$version_dir/files.zip"
"$PHP" "$SCRIPT_DIR/snapshot-record.php" \
    --output-dir="$output_dir" \
    --profile="$profile_name" \
    --slug="$SNAPSHOT_SLUG" \
    --branch="$MOODLE_BRANCH" \
    --release="$moodle_release" \
    --version-plugin="$VERSION_PLUGIN" \
    --version="$plugin_version" \
    --version-ref="$version_plugin_ref" \
    --version-commit="$plugin_commit" \
    --moodle-commit="$moodle_commit" \
    --mchef-commit="$MCHEF_COMMIT" \
    --playground-tag="$playground_tag" \
    --playground-commit="$playground_commit" \
    --build-commit="$build_commit" \
    "${setup_options[@]}"
step "checking $version_dir"
"$PHP" "$SCRIPT_DIR/check-snapshot.php" "$version_dir"
build_finished=1
step "done in $((SECONDS / 60)) minutes $((SECONDS % 60)) seconds: $version_dir"
