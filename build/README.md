# Snapshot build

## build-snapshot.sh
Builds a new mchef site from a profile, scrubs it, and writes the snapshot to `<output-dir>` with its record.

```sh
build/build-snapshot.sh <profile> <playground-tag> <output-dir>
```

- `<profile>` is a folder in `build/profiles/`, such as `coursework-demo`. It sets what goes in the snapshot.
- `<playground-tag>` is the ucl-isd/moodle-playground release tag to build with, such as `ucl-v1`.
- `<output-dir>` is the top of a snapshots repo checkout, or an empty folder.
- The build writes `data/<slug>/<moodle branch>/<moodle release>/<plugin version>/` in `<output-dir>`, with `db.sq3`,
  `files.zip` and `snapshot.json`. For example `data/coursework-demo/MOODLE_405_STABLE/4.5.16/2026082701/`. That folder
  must not exist yet, and `index.json` must not have an entry for it.
- The build adds an entry for that folder to `index.json` in `<output-dir>`. `index.json` is created if it is missing.
- The build needs git, docker, unshare, composer, python3, zip, openssl, timeout, ss and PHP 8.1 to 8.3 with
  `pdo_sqlite`, `zip` and `openssl`. Set `PHP` to use a PHP that is not on the path.
- The build exits 0 on success. It exits 1 when an argument, a tool, the recipe, a leftover site or an existing version
  folder stops it before the site is built. It exits 2 on any other failure, and the message says which step failed.
- The build prints how long it took.

What the build does, in order:
- Checks the arguments, the tools, the port of the site and that no site of the profile is left from an earlier build.
- Reads the version of the version plugin of the profile from `version.php`, at its ref in the recipe. It stops if the
  version folder or its `index.json` entry exists.
- Clones mchef at `MCHEF_COMMIT`, and fetches the playground tag `<playground-tag>`. It stops if `moodleTag` in the
  recipe is not `MOODLE_REF` from `.github/workflows/ucl-release.yml` in the playground release. Each `ucl-v*` tag is
  locked to one commit. The build fetches the tag, not a branch with the same name.
- Builds a new moodle site with mchef from the recipe of the profile, with a random database password and admin
  password. It stops if the site is not running or moodle did not finish installing.
- Stops if moodle in the site is not at `MOODLE_COMMIT` from `ucl-release.yml`, or if the version plugin is not at the
  commit its version was read from.
- Runs `setup.sh` of the profile, if it has one.
- Sets the site name to Moodle Playground, short name Playground, as the playground uses. mchef installs moodle as
  mchef-MOODLE. It also sets `noreplyaddress` to `noreply@localhost` and empties `chat_serverhost`.
- Exports the database to SQLite with mchef.
- Copies the moodle code out of the site and patches it with the playground `patch-moodle-source.sh`.
- Runs the playground `generate-install-snapshot.sh` on the export with `PREBUILT_DB_PATH`.
  - It fills in each setting the site has not set, with its default value.
  - It records the versions of the code in `allversionshash`.
  - It deletes the queued tasks without running them.
  - It builds the theme cache. The build leaves the cache out for now. A theme profile will publish it as
    `localcache.zip`.
- Scrubs the result with `scrub-snapshot.php`.
- Stops if the scrubbed file still has an old salt or LTI private key from the export.
- Exports the files the scrubbed database uses with mchef. It stops if the zip is over 50 MB. The playground resource
  loader stops at 50 MB.
- Writes the version folder and runs `snapshot-record.php`.
- Runs `check-snapshot.php` on the version folder. A failed check fails the build.

The export has the real passwords and keys of the site. The patch script, `generate-install-snapshot.sh` and the scrub
run without network access, with `unshare -rn`. This stops their network traffic. It does not block the docker socket,
and it is not a sandbox for hostile code. `generate-install-snapshot.sh` and the scrub also run with only `PATH`,
`HOME`, `TMPDIR` and the variables they need, and every temporary file goes in the temporary folder of the build. The
build runs PHP with Xdebug off. Xdebug prints the value of every function argument in a warning.

mchef runs with a home folder in the temporary folder of the build. It cannot see or remove another mchef site.

At the end, pass or fail, the build removes the mchef site, its volumes and image, and the temporary folder. It warns
about anything it could not remove. A version folder from a failed build is moved out of `<output-dir>` and its path
printed, and `index.json` is put back as it was. `mchef destroy` leaves the volumes and image behind. The build removes
those itself.

`buildCommit` in `snapshot.json` ends in `-modified` when `build/` has uncommitted changes. Only a build from committed
files is published.

## Profiles
A profile is a folder in `build/profiles/`. `build-snapshot.sh` builds the same way for every profile. The profile
says what goes in the site.

- `profile.sh` sets `SNAPSHOT_SLUG`, `MOODLE_BRANCH`, `VERSION_PLUGIN` and `VERSION_PLUGIN_PATH`. The version of
  `VERSION_PLUGIN` becomes the version folder. It can define `check_profile`, which the build runs before anything is
  built.
- `recipe.mrecipe.json` is the recipe for the mchef site. Its `moodleTag` must be a moodle release tag, such as
  `v4.5.16`. Each profile needs a `containerPrefix`, host and port no other profile uses.
- `setup.sh` is optional. The build runs it after the site is built and before the export. It can use `container`,
  `moodle_path` and `work_dir`, and add `--setup=<name>=<value>` options to `setup_options` for `snapshot.json`.
- `checks.php` is optional. It defines check functions and returns a list of them. `check-snapshot.php` runs them
  after the general checks.
- `test_checks.php` is optional. `tests/test_check.php` runs its cases after the general cases.

`localcache.zip` is reserved for theme profiles. No profile publishes one yet.

### coursework-demo
The coursework demo: the demo course `cwdemo` with 63 courseworks, 3 markers and 10 students.

- `setup.sh` installs the coursework demo tool at `DEMO_TOOL_COMMIT`, runs it to build the demo course, and uninstalls
  it. The playground does not have its code. The demo course, users and courseworks stay.
- git must be able to read ucl-isd/moodle-tool_courseworkdemo, an internal repo. `check_profile` stops the build if
  it cannot.
- `checks.php` checks the demo course and users, PDF annotation, and that the site was built fresh without the tool.
- coursework-demo uses Boost. The playground already ships a cache for Boost, and the profile publishes no
  `localcache.zip`.
- To check it, log in as `cwdemo_marker1` with the password `password` and open a submission PDF.
- The address of the build site, `http://mchef-cwsnapshot.test:8091`, stays in `siteidentifier`, the MNet host row, two
  admin preset rows and the Shibboleth instructions. It only worked during the build.

The recipe. JSON has no comments. The reasons for its values are here.

- Set `moodleTag` to `MOODLE_REF` of the playground release, now `v4.5.16`. The build stops when they differ.
- `phpVersion` 8.3 and `dbType` mysql are the setup the coursework demo tool was tested on.
- The coursework `branch` is the ref the build uses, a tag or a branch. The version in its `version.php` becomes the
  version folder.
- Keep `mountPlugins` true. mchef looks for `version.php` in a plugin repo. Coursework ships two subplugins inside it,
  the candidate providers in `candidateprovider/`, each with a `version.php`. Without mounting, mchef stops on a repo
  with more than one `version.php`.
- The coursework demo tool stays out of the recipe. mchef clones every recipe plugin again inside the docker image, with
  no GitHub sign in and only by branch or tag. The tool repo is internal, and the snapshot needs it at one commit.
  `setup.sh` clones it here at `DEMO_TOOL_COMMIT` and copies it in.
- `containerPrefix` `cwsnapshot`, the host and the ports are used by no other site. The build removes the site at the
  end.

## publish-snapshot.sh
Stages a built snapshot for its commit to the snapshots repo. This is the only way to publish a snapshot.

```sh
build/publish-snapshot.sh <version-folder>
```

- `<version-folder>` is `data/<slug>/<branch>/<release>/<version>` in a checkout of the snapshots repo.
- It runs `check-snapshot.php --publishing`, then stages `index.json`, `snapshot.json` and the files `snapshot.json`
  lists, by name.
- It stops if anything else is staged, before or after. It does not commit or push.
- It exits 0 when the snapshot is staged, 1 on bad arguments, and 2 when a check fails or the staged files differ.

Review the staged files, then commit and push them to main. Pushing any branch or pull request with them publishes
them too.

Before you push a new snapshot, load it in a local playground and check it works. Keep a screenshot.

## snapshot-record.php
Writes `snapshot.json` for a version folder and adds the version folder to `index.json`. `build-snapshot.sh` runs it
after it copies `db.sq3` and `files.zip` into the version folder. The checks run after it. Its options are in the
comment at the top of the file.

- It reads the moodle version and release, the site identifier and every plugin version from `db.sq3`, opened
  read only.
- It stops if the moodle release or the version of the version plugin in `db.sq3` does not match the version folder.
- It records the profile, the version plugin with its ref and commit, and the `--setup` values of the profile.
- It records the size and sha256 of `db.sq3`, `files.zip` and `localcache.zip` when there is one. The PR preview
  Action checks each file against them.
- It stops if `index.json` already has the version folder.
- It writes `index.json` last, through a temporary file renamed into place. Entries already in it are kept in order.
  Each entry has the slug, branch, release, version, playground tag and the path of `snapshot.json`.

## check-snapshot.php
Checks a built snapshot before it is published. `build-snapshot.sh` runs it as its last step. `publish-snapshot.sh`
runs it again with `--publishing`.

```sh
php check-snapshot.php <version-folder> [--publishing]
```

- `<version-folder>` is `data/<slug>/<branch>/<release>/<version>` in a build output or a snapshots repo checkout.
- It reports every problem, then exits 2. A check that cannot run is reported too, and the other checks still run. It
  exits 1 on bad arguments or a missing file.
- PHP needs `pdo_sqlite` and `zip`.

What it checks:
- `snapshot.json` has every field of schema 1, and `index.json` has an entry for it.
- The version folder has `db.sq3`, `files.zip` and `snapshot.json`, and `localcache.zip` only when `snapshot.json`
  lists it. The size and sha256 of each listed file match `snapshot.json`. `db.sq3` is at most 100 MB, the most GitHub
  takes in one file. `files.zip` is at most 50 MB, the most the playground loads.
- The version of the version plugin is the same in `db.sq3`, `snapshot.json` and the version folder.
- The moodle release in `db.sq3` matches the release folder.
- Every `pathto` setting and the three `additionalhtml` settings are empty.
- `siteidentifier` is at least 20 characters, and every user in `siteadmins` exists.
- The site language is `en`.
- There is no `upgraderunning` setting, no error in `upgrade_log`, maintenance mode is off and there is no
  `maintenance_later` setting.
- What the scrub removes is gone: every account except guest has the password `password` with the moodle login, the
  sessions, config log and standard log tables are empty, and the file has no SQLite statistics tables and no free
  pages.
- Each file in `files.zip` is at `aa/bb/<sha1>` with matching content. `files.zip` has every file `db.sq3` uses and no
  other, and at most 65,534 files.
- With `--publishing`, `buildCommit` does not end in `-modified`.
- The checks in `checks.php` of the profile.

## scrub-snapshot.php
Removes secrets from a moodle SQLite snapshot before it is published.

```sh
php scrub-snapshot.php <moodle-dir> <in.sq3> <out.sq3>
```

- `<moodle-dir>` is a moodle code folder with the playgrounds SQLite driver files and the same plugins as the snapshot.
  It must have no `config.php`, because the scrub writes one there while it runs.
- `<in.sq3>` is the snapshot to scrub. It is not changed.
- `<out.sq3>` is where the result is written. It must not exist.
- SQLite keeps the bytes of deleted rows in the file. The secrets the scrub clears are still in its working file. The
  scrub writes the result with `VACUUM INTO`, which builds a new file only from the rows that still exist.
- PHP needs `pdo_sqlite`.
- The working copy goes in `$TMPDIR`.
- The scrub exits 0 on success, 1 on bad arguments or when moodle fails to start, and 2 on failure.
- `SCRUB_DEBUG=1` also prints every password setting found, and a stack trace on failure.

What the scrub changes, in order:
- Clears every setting the site declares as a password. These are found automatically by class
  (`admin_setting_configpasswordunmask`, `admin_setting_encryptedpassword` and their subclasses).
- Clears the plain text secrets and server paths listed in `scrub-rules.php`.
- Clears the settings moodle marks as sensitive in `adminpresets/sensiblesettings`.
- Gives the salts and secrets listed in `scrub-rules.php` new random values.
- Deletes the secret keys listed there. moodle makes new ones when needed.
- Creates new LTI signing keys. moodle only makes them at install, and the LTI pages fail without them.
- Sets the password of every account except guest to the playgrounds default, `password`, with the moodle login.
- Deletes the secrets, sessions and history in the tables listed in `scrub-rules.php`, including the logs.
- Clears the secret columns and values listed there.
- Turns off lesson passwords.
- Deletes the file records listed in `scrub-rules.php`, such as backups and privacy exports. The files export then leaves
  those files out.
- Deletes the user preferences listed in `scrub-rules.php`. This also unlocks every account.
- Drops the SQLite statistics tables.

The scrub stops without writing a result if a plugin in the snapshot is missing from `<moodle-dir>` or at another
version, or if a table or column in `scrub-rules.php` is not in the snapshot. Rules for a plugin that is not installed
are skipped.

Everything else is kept, including messages, the site identifier and the admin account.

A secret that is not a password setting and is not in `scrub-rules.php` is published. Add new plugin secrets to the
rules file.

## The GitHub workflows
`.github/workflows/build.yml` builds and publishes a snapshot on a GitHub runner, with the same `build-snapshot.sh`.

- Start it by hand from main: Actions, Build and publish a snapshot, Run workflow. Choose the profile and the
  playground tag.
- Anyone with write access to the repo can run it. The `publish` environment keeps the deploy key secret and lets the
  job run only from main.
- An empty playground tag means the newest `ucl-v` release.
- With Publish off, the job builds, checks and tests the snapshot but publishes nothing.
- The job builds, checks and runs `publish-snapshot.sh`. It commits and pushes to main only when every check passes.
  Nothing from a failed build leaves the runner.
- Before it publishes, the job loads the new snapshot in the live playground with `playground-test.mjs`, served from the
  runner. It follows the steps in `playground-test.json` of the profile: log in as a test user and open each page,
  which must show its expected text. A failed step stops the run before anything is published. The screenshots are
  kept with the run.
- After the push, the job fetches each published file from GitHub and compares its sha256 with the file it built.
- The run summary has a playground link that loads the new snapshot.
- A version that is already published ends the run green. Nothing is built.
- Only demo profiles are offered. A profile built from a real database must not run on the runner of a public repo,
  because its logs are public. Build it locally.
- The coursework demo tool repo is internal. A step before the build copies it with the read only deploy key in the
  `DEMO_TOOL_DEPLOY_KEY` secret of the `publish` environment, then deletes the key. The build reads the copy.
- The logs are public. Do not add `set -x` or `SCRUB_DEBUG` to the workflow.

`.github/workflows/test.yml` runs `test_check.php`, `test_record.php` and `test_scrub.php` on every change to `build/`.
The scrub test copies moodle, patches it with the playground scripts and takes `install.sq3` from the playground
release.

## Tests

### test_scrub.php
```sh
php tests/test_scrub.php --moodle=<moodle-dir> --input=<install.sq3> [--php=<php>] [--workdir=<dir>]
```

The test writes a fake secret for every rule and every password setting declared in the moodle code into a copy of
the snapshot. It runs the scrub, then checks that each fake secret is gone, as rows and as bytes anywhere in the file.
It also checks that every table the scrub should not empty keeps its rows, that the file has no free pages, and that
the scrub stops on bad input.

Before the scrub, the test runs the same checks on the copy. The fake secrets are still in it. Every check should
report an error for every item it checks. A check that reports fewer is broken, and the test marks it FAIL.

While it runs, the test copies a fake plugin, `tests/fixtures/local_scrubtest`, into `<moodle-dir>/local/scrubtest`
and removes it at the end. The plugin declares one password setting of each kind and has two tables. That lets the
test check the plugin rules on a plugin that is installed.

- `--moodle` is a moodle folder set up as for the scrub.
- `--input` is the snapshot to test with, such as the playgrounds `install.sq3`.
- `--php` is the PHP that runs the scrub. It defaults to the PHP running the tests. Both need `pdo_sqlite` and `openssl`.
- `--workdir` is where the test keeps its files. It defaults to a new temporary folder.

### test_check.php
```sh
php tests/test_check.php --input=<version-folder> [--php=<php>] [--workdir=<dir>]
```

The test copies `index.json` and the version folder of a good build once for each case, adds one fault and runs
`check-snapshot.php`. A case passes when the check reports that fault and nothing else. A few cases allow more, and say
why. After a fault in `db.sq3` or `files.zip`, the case writes their new size and sha256 into `snapshot.json`. Only the
check of that fault then fails. The cases of the profile run after, from `test_checks.php` in its folder.

The good copy must pass first, with and without `--publishing`. Without that, a case could pass on any problem.

- `--input` is a version folder from a build that passes `check-snapshot.php`.
- `--php` is the PHP that runs the checks. It defaults to the PHP running the tests. Both need `pdo_sqlite` and `zip`.
- `--workdir` is a new folder for the test files. It must not exist. It defaults to a new temporary folder.
- The test exits 0 when every case passes, and 1 when a case fails or the arguments are bad.

### test_record.php
```sh
php tests/test_record.php --input=<version-folder> [--php=<php>] [--workdir=<dir>]
```

The test copies `db.sq3` and `files.zip` of a good build into a new output folder for each case, sets up one fault
and runs `snapshot-record.php`. A case passes when the script exits with the expected code and message. A case that
stops must leave no `snapshot.json`, no temporary file and `index.json` as it was. It needs no moodle and no docker.

- `--input` is a version folder from a build that passes `check-snapshot.php`.
- `--php` is the PHP that runs the script. It defaults to the PHP running the tests. It needs `pdo_sqlite`.
- `--workdir` is a new folder for the test files. It must not exist. It defaults to a new temporary folder.
- The test exits 0 when every case passes, and 1 when a case fails or the arguments are bad.
