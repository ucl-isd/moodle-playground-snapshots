<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Removes secrets from a moodle SQLite snapshot before it is published.
 *
 * php scrub-snapshot.php <moodle-dir> <in.sq3> <out.sq3>
 *
 * - <moodle-dir> is a moodle code folder with the playgrounds SQLite driver files and the same plugins as the snapshot.
 *   It must have no config.php, because the scrub writes one there while it runs.
 * - <in.sq3> is the snapshot to scrub. It is not changed.
 * - <out.sq3> is where the result is written. It must not exist.
 *
 * The scrub reads the sites settings tree from <moodle-dir> to find every setting declared as a password.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

if (PHP_SAPI != 'cli') {
    exit(1);
}
define('MOODLE_INTERNAL', true);

/**
 * Prints the message to stderr and exits with the code.
 *
 * @param string $message
 * @param int $code
 */
function scrub_fail(string $message, int $code = 2): void {
    fwrite(STDERR, "scrub-snapshot: $message\n");
    exit($code);
}

/**
 * Removes a folder.
 *
 * @param string $dir
 */
function scrub_remove_dir(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($dir);
}

if ($argc != 4) {
    scrub_fail('needs three arguments, <moodle-dir> <in.sq3> <out.sq3>', 1);
}
[, $moodledir, $infile, $outfile] = $argv;
$moodledir = rtrim($moodledir, '/');

if (!is_file("$moodledir/lib/setup.php")) {
    scrub_fail("$moodledir is not a moodle folder", 1);
}
if (!is_file("$moodledir/lib/dml/sqlite3_pdo_moodle_database.php")) {
    scrub_fail("$moodledir moodle folder does not have the sqlite driver present", 1);
}
if (!is_file($infile)) {
    scrub_fail("$infile does not exist", 1);
}
if (file_exists($outfile)) {
    scrub_fail("$outfile already exists", 1);
}
if (!extension_loaded('pdo_sqlite')) {
    scrub_fail('PHP does not have the pdo_sqlite extension', 1);
}

if (file_exists("$moodledir/config.php")) {
    scrub_fail("$moodledir already has a config.php. If an earlier scrub was stopped, delete this config.php and run again.", 1);
}
// Moodles setup changes the current folder. Relative paths are made absolute first.
$moodledir = realpath($moodledir);
$outdir = realpath(dirname($outfile));
if (!$outdir) {
    scrub_fail(dirname($outfile) . ' does not exist', 1);
}
$outfile = "$outdir/" . basename($outfile);

$rules = require(__DIR__ . '/scrub-rules.php');

// The scrub works on a copy. The input is not changed.
$workdir = sys_get_temp_dir() . '/scrub-snapshot-' . bin2hex(random_bytes(6));
if (!mkdir($workdir, 0700)) {
    scrub_fail("$workdir could not be created");
}
register_shutdown_function('scrub_remove_dir', $workdir);
$workfile = "$workdir/work.sq3";
if (!copy($infile, $workfile)) {
    scrub_fail("$infile could not be copied to $workfile");
}
foreach (['sessions', 'muc', 'cache', 'localcache', 'temp'] as $sub) {
    mkdir("$workdir/moodledata/$sub", 0700, true);
}

// The site settings point moodle at the working copy.
// They are written as a config.php in the moodle folder, which is removed when the scrub ends.
$settings = [
    'dbtype' => 'sqlite3',
    'dblibrary' => 'pdo',
    'dbhost' => 'localhost',
    'dbname' => 'moodle_snapshot',
    'dbuser' => '',
    'dbpass' => '',
    'prefix' => 'mdl_',
    'dboptions' => ['dbpersist' => 0, 'file' => $workfile],
    'wwwroot' => 'http://localhost',
    'dataroot' => "$workdir/moodledata",
    'cachedir' => "$workdir/moodledata/cache",
    'localcachedir' => "$workdir/moodledata/localcache",
    'tempdir' => "$workdir/moodledata/temp",
    'admin' => 'admin',
    'directorypermissions' => 0700,
    'debug' => 0,
    'debugdisplay' => 0,
    // Moodle sends web requests through a proxy at a closed local port. They fail at once and reach no service.
    // This stops a plugin calling its service with the real credentials while the scrub runs.
    'proxyhost' => '127.0.0.1',
    'proxyport' => 9,
    'proxybypass' => '',
];
$configphp = "<?php\n// Written by scrub-snapshot.php. Removed after processing.\n"
    . "unset(\$CFG);\nglobal \$CFG;\n\$CFG = new stdClass();\n";
foreach ($settings as $name => $value) {
    $configphp .= "\$CFG->$name = " . var_export($value, true) . ";\n";
}
$configphp .= "require_once(__DIR__ . '/lib/setup.php');\n";

$configpath = "$moodledir/config.php";
if (file_put_contents($configpath, $configphp, LOCK_EX) === false) {
    scrub_fail("$configpath could not be written");
}
register_shutdown_function('unlink', $configpath);

define('CLI_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
define('NO_UPGRADE_CHECK', true);
define('CACHE_DISABLE_ALL', true);

require_once($configpath);
require_once($CFG->libdir . '/adminlib.php');

global $DB;
$report = [];

/**
 * Finds every setting a rule matches, by exact name or by prefix.
 *
 * @param string $plugin 'core' for the config table
 * @param string $name a name, or a prefix ending in '%'
 * @return string[]
 */
function scrub_setting_names(string $plugin, string $name): array {
    if (!str_ends_with($name, '%')) {
        return [$name];
    }
    $prefix = substr($name, 0, -1);
    $names = [];
    foreach (array_keys((array)get_config($plugin)) as $settingname) {
        if (str_starts_with($settingname, $prefix)) {
            $names[] = $settingname;
        }
    }
    return $names;
}

/**
 * Clears a setting.
 *
 * @param string $plugin 'core' for the config table
 * @param string $name
 * @return bool whether it had a value
 */
function scrub_clear_setting(string $plugin, string $name): bool {
    if (get_config($plugin, $name) == '') {
        return false;
    }
    $component = null;
    if ($plugin != 'core') {
        $component = $plugin;
    }
    set_config($name, '', $component);
    return true;
}

/**
 * Collects every setting below a node of the settings tree.
 *
 * @param part_of_admin_tree $node
 * @return admin_setting[]
 */
function scrub_all_settings(part_of_admin_tree $node): array {
    $settings = [];
    if ($node instanceof admin_category) {
        foreach ($node->get_children() as $child) {
            $settings = array_merge($settings, scrub_all_settings($child));
        }
    } else if ($node instanceof admin_settingpage) {
        foreach ($node->settings as $setting) {
            $settings[] = $setting;
        }
    }
    return $settings;
}

/**
 * Stops the scrub when a table named in scrub-rules.php is not in the snapshot.
 *
 * @param string $table
 */
function scrub_check_table(string $table): void {
    global $DB;
    if (!$DB->get_manager()->table_exists($table)) {
        throw new RuntimeException("$table is in scrub-rules.php but not in the snapshot");
    }
}

/**
 * Deletes every row of a table.
 *
 * @param string $table
 * @return int the number of rows deleted
 */
function scrub_empty_table(string $table): int {
    global $DB;
    scrub_check_table($table);
    $count = $DB->count_records($table);
    if ($count) {
        $DB->delete_records($table);
    }
    return $count;
}

/**
 * Clears the secret columns of a table.
 *
 * @param string $table
 * @param string[] $columns
 * @return string[] a report line for each column that had values
 */
function scrub_clear_columns(string $table, array $columns): array {
    global $DB;
    scrub_check_table($table);
    $unique = [];
    foreach ($DB->get_indexes($table) as $index) {
        if ($index['unique']) {
            foreach ($index['columns'] as $indexcolumn) {
                $unique[$indexcolumn] = true;
            }
        }
    }
    $info = $DB->get_columns($table);
    $report = [];
    foreach ($columns as $column) {
        if (!isset($info[$column])) {
            throw new RuntimeException("$table.$column is in scrub-rules.php but not in the snapshot");
        }
        $select = "$column IS NOT NULL AND $column <> ''";
        $count = $DB->count_records_select($table, $select);
        if (!$count) {
            continue;
        }
        if (isset($unique[$column])) {
            $DB->execute("UPDATE {{$table}} SET $column = " . $DB->sql_concat("'scrubbed-'", 'id') . " WHERE $select");
        } else {
            $blank = null;
            if ($info[$column]->not_null) {
                $blank = '';
            }
            $DB->set_field_select($table, $column, $blank, $select);
        }
        $report[] = "cleared $count rows of $table.$column";
    }
    return $report;
}

/**
 * Checks whether a plugin is installed in the snapshot.
 *
 * @param string $component
 * @return bool
 */
function scrub_plugin_installed(string $component): bool {
    $plugininfo = core_plugin_manager::instance()->get_plugin_info($component);
    if (!$plugininfo) {
        return false;
    }
    if ($plugininfo->versiondb == null) {
        return false;
    }
    return true;
}

try {
    // Example: the snapshot has mod_coursework, but the moodle folder does not.
    // moodle then builds no settings for mod_coursework, and the scrub never finds its password settings.
    // To stop that publishing a password, check every plugin first, and stop if any is missing or at another version.
    $mismatches = [];
    foreach (core_plugin_manager::instance()->get_plugins() as $pluginsoftype) {
        foreach ($pluginsoftype as $plugininfo) {
            $status = $plugininfo->get_status();
            if ($status == core_plugin_manager::PLUGIN_STATUS_MISSING || $status == core_plugin_manager::PLUGIN_STATUS_DELETE) {
                $mismatches[] = "$plugininfo->component is in the snapshot but not in $moodledir";
            } else if ($status == core_plugin_manager::PLUGIN_STATUS_UPGRADE) {
                $mismatches[] = "$plugininfo->component is newer in $moodledir than in the snapshot";
            } else if ($status == core_plugin_manager::PLUGIN_STATUS_DOWNGRADE) {
                $mismatches[] = "$plugininfo->component is older in $moodledir than in the snapshot";
            }
        }
    }
    if ($mismatches) {
        throw new RuntimeException(implode("\n", $mismatches));
    }

    // Run as the admin so every settings page is loaded.
    \core\session\manager::set_user(get_admin());

    // Clear every setting the site declares as a password.
    $passwordcount = 0;
    $seen = [];
    foreach (scrub_all_settings(admin_get_root(true, true)) as $setting) {
        if (
            !($setting instanceof admin_setting_configpasswordunmask) &&
            !($setting instanceof admin_setting_encryptedpassword)
        ) {
            continue;
        }
        $plugin = 'core';
        if (!empty($setting->plugin)) {
            $plugin = $setting->plugin;
        }
        $key = "$plugin/$setting->name";
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        if (getenv('SCRUB_DEBUG')) {
            fwrite(STDERR, "scrub-snapshot: password setting $key\n");
        }
        if (scrub_clear_setting($plugin, $setting->name)) {
            $report[] = "cleared password setting $key";
        }
        $passwordcount++;
    }
    if ($passwordcount == 0) {
        throw new RuntimeException('the settings tree has no password settings, so it did not load fully');
    }
    $report[] = "checked $passwordcount password settings";

    // Clear the plain text secrets listed in scrub-rules.php.
    foreach ($rules['clear_settings'] as [$plugin, $rule]) {
        foreach (scrub_setting_names($plugin, $rule) as $name) {
            if (scrub_clear_setting($plugin, $name)) {
                $report[] = "cleared setting $plugin/$name";
            }
        }
    }

    // Moodle keeps a list of the settings it treats as sensitive in adminpresets/sensiblesettings.
    // Clear every setting on that list.
    // Each entry is name@@plugin. The plugin none means a core setting.
    $sensiblesettings = get_config('adminpresets', 'sensiblesettings');
    if ($sensiblesettings) {
        foreach (explode(',', $sensiblesettings) as $entry) {
            $entry = trim($entry);
            if (!str_contains($entry, '@@')) {
                continue;
            }
            [$name, $plugin] = explode('@@', $entry);
            if ($plugin == 'none') {
                $plugin = 'core';
            }
            if (scrub_clear_setting($plugin, $name)) {
                $report[] = "cleared setting $plugin/$name";
            }
        }
    }

    // Give the salts and secrets listed in scrub-rules.php new random values.
    foreach ($rules['randomise_settings'] as [$plugin, $name, $length]) {
        if ($plugin == 'core') {
            set_config($name, random_string($length));
            $report[] = "randomised setting core/$name";
        } else if (get_config($plugin, $name) !== false) {
            set_config($name, random_string($length), $plugin);
            $report[] = "randomised setting $plugin/$name";
        }
    }

    // Delete the secret keys listed in scrub-rules.php.
    foreach ($rules['delete_settings'] as [$plugin, $name]) {
        if (get_config($plugin, $name) !== false) {
            $component = null;
            if ($plugin != 'core') {
                $component = $plugin;
            }
            unset_config($name, $component);
            $report[] = "deleted setting $plugin/$name";
        }
    }

    // Create new LTI keys.
    foreach ($rules['replace_keys'] as [$plugin, $kidname, $keyname, $file, $function]) {
        if (!core_component::get_component_directory($plugin)) {
            continue;
        }
        $oldkey = get_config($plugin, $keyname);
        unset_config($kidname, $plugin);
        unset_config($keyname, $plugin);
        require_once($CFG->dirroot . '/' . $file);
        $warning = $function();
        if ($warning) {
            throw new RuntimeException("$function could not make a key, $warning");
        }
        $newkey = get_config($plugin, $keyname);
        if (!$newkey || $newkey == $oldkey) {
            throw new RuntimeException("$plugin/$keyname was not replaced");
        }
        $report[] = "replaced setting $plugin/$keyname";
    }

    // Set the password of every account except guest to the playgrounds default: 'password'.
    // The guest password stays guest. The Access as a guest button on the login page sends it.
    // Every account except guest also gets the moodle login. A single sign on service does not exist in the playground.
    if (!get_admin()) {
        throw new RuntimeException('the site has no admin account');
    }
    $notguest = 'id <> ?';
    $count = $DB->count_records_select('user', $notguest, [$CFG->siteguest]);
    $DB->set_field_select('user', 'password', hash_internal_user_password('password'), $notguest, [$CFG->siteguest]);
    $DB->set_field_select('user', 'auth', 'manual', $notguest, [$CFG->siteguest]);
    $report[] = "set the password of $count accounts: 'password'";
    $report[] = "set the login of $count accounts: 'manual'";

    // Delete the secrets, sessions and history in the tables listed in scrub-rules.php.
    foreach ($rules['empty_tables'] as $table) {
        $count = scrub_empty_table($table);
        if ($count) {
            $report[] = "deleted $count rows from $table";
        }
    }
    foreach ($rules['empty_plugin_tables'] as $component => $tables) {
        if (!scrub_plugin_installed($component)) {
            $report[] = "skipped the tables of $component because it is not installed";
            continue;
        }
        foreach ($tables as $table) {
            $count = scrub_empty_table($table);
            if ($count) {
                $report[] = "deleted $count rows from $table";
            }
        }
    }

    // Clear the secret columns and values listed in scrub-rules.php.
    foreach ($rules['clear_columns'] as $table => $columns) {
        $report = array_merge($report, scrub_clear_columns($table, $columns));
    }
    foreach ($rules['clear_plugin_columns'] as $component => $tables) {
        if (!scrub_plugin_installed($component)) {
            $report[] = "skipped the columns of $component because it is not installed";
            continue;
        }
        foreach ($tables as $table => $columns) {
            $report = array_merge($report, scrub_clear_columns($table, $columns));
        }
    }
    foreach ($rules['clear_named_values'] as [$table, $namecol, $valuecol, $names]) {
        scrub_check_table($table);
        [$in, $params] = $DB->get_in_or_equal($names, SQL_PARAMS_NAMED);
        $count = $DB->count_records_select($table, "$namecol $in AND $valuecol <> ''", $params);
        if (!$count) {
            continue;
        }
        $DB->set_field_select($table, $valuecol, '', "$namecol $in", $params);
        $report[] = "cleared $count rows of $table.$valuecol named " . implode(', ', $names);
    }

    // Turn off lesson passwords. The passwords themselves were cleared with the secret columns.
    $count = $DB->count_records('lesson', ['usepassword' => 1]);
    if ($count) {
        $DB->set_field('lesson', 'usepassword', 0, ['usepassword' => 1]);
        $report[] = "turned off the password of $count lessons";
    }

    // A backup copies a whole course or activity, secrets included. A privacy export copies all the data of one user.
    // The files export only packs files that still have a record in the snapshot.
    // Deleting the records of the file areas listed in scrub-rules.php keeps those files out of the export.
    foreach ($rules['delete_file_areas'] as [$component, $filearea]) {
        $conditions = ['component' => $component];
        $area = $component;
        if ($filearea != null) {
            $conditions['filearea'] = $filearea;
            $area = "$component/$filearea";
        }
        $count = $DB->count_records('files', $conditions);
        if ($count) {
            $DB->delete_records('files', $conditions);
            $report[] = "deleted $count file records in $area";
        }
    }

    // Delete the user preferences listed in scrub-rules.php.
    [$in, $params] = $DB->get_in_or_equal($rules['delete_user_preferences']);
    $count = $DB->count_records_select('user_preferences', "name $in", $params);
    if ($count) {
        $DB->delete_records_select('user_preferences', "name $in", $params);
        $report[] = "deleted $count rows from user_preferences";
    }

    // Delete logs in case anything got written to logs from previous steps.
    $DB->delete_records('config_log');
    $DB->delete_records('logstore_standard_log');

    // Drop the SQLite statistics tables. sqlite_stat4 stores sample values from indexed columns, cleared secrets included.
    $stattables = $DB->get_fieldset_sql("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'sqlite_stat%'");
    foreach ($stattables as $stattable) {
        $DB->change_database_structure("DROP TABLE $stattable");
        $report[] = "dropped table $stattable";
    }

    // Deleting a row in SQLite does not wipe it. Its bytes stay in the file-based storage until something overwrites them.
    // The secrets cleared above are therefore still in the working file.
    // VACUUM INTO writes a new file built only from the rows that still exist, leaving the old bytes behind.
    // It runs on the moodle connection, because a second connection to the working file is refused as locked.
    $DB->execute('VACUUM INTO ?', [$outfile]);
    $DB->dispose();
    $check = new PDO('sqlite:' . $outfile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $integrity = $check->query('PRAGMA integrity_check')->fetchColumn();
    $check = null;
    if ($integrity != 'ok') {
        throw new RuntimeException("$outfile failed the SQLite integrity check, $integrity");
    }
} catch (Throwable $e) {
    if (is_file($outfile)) {
        unlink($outfile);
    }
    $message = $e->getMessage();
    if (getenv('SCRUB_DEBUG')) {
        $message .= "\n" . $e->getTraceAsString();
    }
    scrub_fail($message);
}

foreach ($report as $line) {
    fwrite(STDERR, "scrub-snapshot: $line\n");
}
fwrite(STDERR, "scrub-snapshot: wrote the scrubbed snapshot to $outfile\n");
exit(0);
