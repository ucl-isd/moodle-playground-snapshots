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
 * Tests scrub-snapshot.php on a real moodle snapshot.
 *
 * The test writes a fake secret for every rule into a copy of the snapshot and runs the scrub.
 * It then checks that each fake secret is gone, as rows and as bytes anywhere in the file.
 * Every check also runs on the copy before the scrub, where it must fail.
 * While it runs, a fake plugin from tests/fixtures/local_scrubtest is copied into <moodle-dir>/local/scrubtest.
 *
 * php test_scrub.php --moodle=<moodle-dir> --input=<install.sq3> [--php=<php>] [--workdir=<dir>]
 *
 * - --moodle is a moodle folder set up as scrub-snapshot.php describes.
 * - --input is the snapshot to test with, such as the playgrounds install.sq3.
 * - --php is the PHP that runs the scrub. It defaults to the PHP running the tests. Both need pdo_sqlite and openssl.
 * - --workdir is where the test keeps its files. It defaults to a new temporary folder.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

if (PHP_SAPI != 'cli') {
    exit(1);
}

/** The table prefix in the snapshot. */
const PREFIX = 'mdl_';

/** The scrub being tested. */
const SCRUB = __DIR__ . '/../scrub-snapshot.php';

/** The rules the scrub reads. */
const RULES = __DIR__ . '/../scrub-rules.php';

/** The version in tests/fixtures/local_scrubtest/version.php. The scrub refuses any other. */
const FAKE_PLUGIN_VERSION = '2026121500';

/** Matches a password setting declared in moodle code, and captures its name. */
const PASSWORD_SETTING_REGEX = '/new\s+\\\\?admin_setting_(?:configpasswordunmask(?:_with_advanced)?|encryptedpassword)' .
    '\s*\(\s*\'([^\']+)\'/';

/**
 * Loads scrub-rules.php.
 *
 * @return array
 */
function load_rules(): array {
    define('MOODLE_INTERNAL', true);
    return require(RULES);
}

/**
 * Finds the password settings declared in the moodle code, by searching its PHP files.
 *
 * @param string $moodle
 * @return array of [plugin, name], keyed by "plugin/name"
 */
function declared_password_settings(string $moodle): array {
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($moodle, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = $file->getPathname();
        if (
            !$file->isFile() ||
            !str_ends_with($path, '.php') ||
            str_contains($path, '/tests/') ||
            str_contains($path, '/vendor/')
        ) {
            continue;
        }
        preg_match_all(PASSWORD_SETTING_REGEX, file_get_contents($path), $matches);
        foreach ($matches[1] as $name) {
            $plugin = 'core';
            $short = $name;
            if (str_contains($name, '/')) {
                [$plugin, $short] = explode('/', $name, 2);
            }
            $found["$plugin/$short"] = [$plugin, $short];
        }
    }
    return $found;
}

/**
 * Finds the folder of a plugin in the moodle folder.
 *
 * A name without an underscore is an activity or a repository. moodle keeps their settings under the bare name.
 *
 * @param string $moodle
 * @param string $plugin
 * @return string|null null when the plugin is not in the moodle folder
 */
function plugin_folder(string $moodle, string $plugin): ?string {
    $types = json_decode(file_get_contents("$moodle/lib/components.json"), true)['plugintypes'];
    foreach ($types as $typefolder) {
        if (!is_dir("$moodle/$typefolder")) {
            continue;
        }
        foreach (scandir("$moodle/$typefolder") as $entry) {
            $subplugins = "$moodle/$typefolder/$entry/db/subplugins.json";
            if (file_exists($subplugins)) {
                $types = array_merge($types, json_decode(file_get_contents($subplugins), true)['plugintypes']);
            }
        }
    }
    $folders = [];
    if (str_contains($plugin, '_')) {
        [$type, $name] = explode('_', $plugin, 2);
        if (isset($types[$type])) {
            $folders[] = "$moodle/$types[$type]/$name";
        }
    }
    $folders[] = "$moodle/mod/$plugin";
    $folders[] = "$moodle/repository/$plugin";
    foreach ($folders as $folder) {
        if (is_dir($folder)) {
            return $folder;
        }
    }
    return null;
}

/**
 * Checks whether a setting name appears in the PHP code of a folder.
 *
 * @param string $folder
 * @param string $name
 * @return bool
 */
function setting_in_code(string $folder, string $name): bool {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (str_ends_with($file->getPathname(), '.php')) {
            $code = file_get_contents($file->getPathname());
            foreach (["'$name'", "\"$name\"", "/$name'", "/$name\""] as $quoted) {
                if (str_contains($code, $quoted)) {
                    return true;
                }
            }
        }
    }
    return false;
}

/**
 * Opens a snapshot file.
 *
 * @param string $path
 * @param bool $readonly
 * @return PDO
 */
function open_db(string $path, bool $readonly = false): PDO {
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
    if ($readonly) {
        $options[PDO::SQLITE_ATTR_OPEN_FLAGS] = PDO::SQLITE_OPEN_READONLY;
    }
    return new PDO('sqlite:' . $path, null, null, $options);
}

/**
 * Executes a query and returns the first column of its first row, or null when there is no result.
 *
 * @param PDO $db
 * @param string $sql
 * @param array $params
 * @return mixed
 */
function query_value(PDO $db, string $sql, array $params = []): mixed {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $value = $stmt->fetchColumn();
    if ($value === false) {
        return null;
    }
    return $value;
}

/**
 * Runs a command and returns its exit code, stdout and stderr.
 *
 * TMPDIR is set to $work, so the scrub writes its temporary files there.
 * A command still running after 600 seconds stops the whole test.
 *
 * @param array $command
 * @param string $work
 * @param string|null $cwd the folder to run in, or the current folder when null
 * @return array [exit code, stdout, stderr]
 */
function run_command(array $command, string $work, ?string $cwd = null): array {
    $env = getenv();
    $env['TMPDIR'] = $work;
    $outfile = tempnam($work, 'out-');
    $errfile = tempnam($work, 'err-');
    $proc = proc_open(
        $command,
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $outfile, 'w'], 2 => ['file', $errfile, 'w']],
        $pipes,
        $cwd,
        $env
    );
    $deadline = time() + 600;
    $status = proc_get_status($proc);
    while ($status['running']) {
        if (time() > $deadline) {
            proc_terminate($proc, 9);
            fwrite(STDERR, 'timed out: ' . implode(' ', $command) . "\n");
            exit(2);
        }
        usleep(100000);
        $status = proc_get_status($proc);
    }
    proc_close($proc);
    $result = [$status['exitcode'], file_get_contents($outfile), file_get_contents($errfile)];
    unlink($outfile);
    unlink($errfile);
    return $result;
}

/**
 * Runs scrub-snapshot.php with the given PHP.
 *
 * @param string $php
 * @param string $scrub
 * @param string $moodle
 * @param string $infile
 * @param string $outfile
 * @param string $work
 * @return array [exit code, stdout, stderr]
 */
function run_scrub(string $php, string $scrub, string $moodle, string $infile, string $outfile, string $work): array {
    return run_command([$php, $scrub, $moodle, $infile, $outfile], $work);
}

/**
 * Writes fake secrets into a copy of the snapshot and keeps a list of them.
 */
class secret_generator {
    /** @var PDO the copy of the snapshot */
    public PDO $db;
    /** @var string[] every fake secret written, and every real secret found */
    public array $secrets = [];

    /**
     * Opens the copy of the snapshot to write fake secrets into.
     *
     * @param string $path
     */
    public function __construct(string $path) {
        $this->db = open_db($path);
    }

    /**
     * Makes a fake secret and adds it to the list.
     *
     * @param string $label
     * @return string
     */
    public function fake_secret(string $label): string {
        $value = "FAKE-SECRET-$label-" . bin2hex(random_bytes(8));
        $this->secrets[] = $value;
        return $value;
    }

    /**
     * Lists the tables in the copy, without the prefix.
     *
     * @return array table names as keys
     */
    public function tables(): array {
        $tables = [];
        $names = $this->db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($names as $name) {
            if (str_starts_with($name, PREFIX)) {
                $tables[substr($name, strlen(PREFIX))] = true;
            }
        }
        return $tables;
    }

    /**
     * Lists the columns of a table with their name, type, default, primary key and whether they can be null.
     *
     * @param string $table
     * @return array
     */
    public function columns(string $table): array {
        return $this->db->query('PRAGMA table_info(' . PREFIX . $table . ')')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Writes a setting into the copy. Any existing value is replaced.
     *
     * @param string $plugin
     * @param string $name
     * @param string $value
     */
    public function set_setting(string $plugin, string $name, string $value): void {
        if ($plugin == 'core') {
            $this->db->prepare('DELETE FROM ' . PREFIX . 'config WHERE name = ?')->execute([$name]);
            $this->db->prepare('INSERT INTO ' . PREFIX . 'config (name, value) VALUES (?, ?)')
                ->execute([$name, $value]);
        } else {
            $this->db->prepare('DELETE FROM ' . PREFIX . 'config_plugins WHERE plugin = ? AND name = ?')
                ->execute([$plugin, $name]);
            $this->db->prepare('INSERT INTO ' . PREFIX . 'config_plugins (plugin, name, value) VALUES (?, ?, ?)')
                ->execute([$plugin, $name, $value]);
        }
    }

    /**
     * Inserts a row into the copy. Required columns left out get a filler value.
     *
     * @param string $table
     * @param array $values column => value
     * @return int the id of the new row
     */
    public function insert_row(string $table, array $values): int {
        // A user row without a username would appear nameless in the test messages.
        if ($table == 'user' && !array_key_exists('username', $values)) {
            $values['username'] = 'secretuser';
        }
        foreach ($this->columns($table) as $column) {
            if (
                $column['pk'] ||
                array_key_exists($column['name'], $values) ||
                !$column['notnull'] ||
                $column['dflt_value'] !== null
            ) {
                continue;
            }
            $type = strtoupper($column['type']);
            $numeric = str_contains($type, 'INT') || str_contains($type, 'NUM') || str_contains($type, 'REAL');
            if ($numeric) {
                $values[$column['name']] = 0;
            } else {
                $values[$column['name']] = 'filler-' . bin2hex(random_bytes(4));
            }
        }
        $sql = 'INSERT INTO ' . PREFIX . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' .
            implode(', ', array_fill(0, count($values), '?')) . ')';
        $this->db->prepare($sql)->execute(array_values($values));
        return (int)$this->db->lastInsertId();
    }

    /**
     * Lists the columns with a single column unique index.
     *
     * @param string $table
     * @return string[]
     */
    public function unique_columns(string $table): array {
        $names = [];
        foreach ($this->db->query('PRAGMA index_list(' . PREFIX . $table . ')')->fetchAll(PDO::FETCH_ASSOC) as $index) {
            if (!$index['unique']) {
                continue;
            }
            $columns = $this->db->query('PRAGMA index_info(' . $index['name'] . ')')->fetchAll(PDO::FETCH_COLUMN, 2);
            if (count($columns) == 1) {
                $names[] = $columns[0];
            }
        }
        return $names;
    }

    /**
     * Lists the columns of a table that are not integers or the primary key, in order.
     *
     * @param string $table
     * @return string[]
     */
    public function text_columns(string $table): array {
        $names = [];
        foreach ($this->columns($table) as $column) {
            if (!$column['pk'] && !str_contains(strtoupper($column['type']), 'INT')) {
                $names[] = $column['name'];
            }
        }
        return $names;
    }
}

/**
 * Reads one setting.
 *
 * @param PDO $db
 * @param string $plugin
 * @param string $name
 * @return string|null null when the setting does not exist
 */
function setting(PDO $db, string $plugin, string $name): ?string {
    if ($plugin == 'core') {
        $value = query_value($db, 'SELECT value FROM ' . PREFIX . 'config WHERE name = ?', [$name]);
    } else {
        $value = query_value(
            $db,
            'SELECT value FROM ' . PREFIX . 'config_plugins WHERE plugin = ? AND name = ?',
            [$plugin, $name]
        );
    }
    return $value;
}

/**
 * Writes a fake secret into the copy for every rule and every declared password setting.
 *
 * @param string $path the copy of the snapshot
 * @param array $rules from scrub-rules.php
 * @param array $declared the password settings found in the moodle code
 * @return array what each check expects to find after the scrub
 */
function generate_secrets(string $path, array $rules, array $declared): array {
    $generator = new secret_generator($path);
    $expected = [
        'clear' => [],
        'randomise' => [],
        'delete' => [],
        'replace' => [],
        'empty' => [],
        'columns' => [],
        'named' => [],
        'preferences' => [],
        'files' => [],
    ];
    $generator->db->beginTransaction();

    // Mark the fake plugin local_scrubtest as installed in the copy.
    // moodle only reads the settings of a plugin that is installed.
    $generator->set_setting('local_scrubtest', 'version', FAKE_PLUGIN_VERSION);
    $generator->db->exec('CREATE TABLE ' . PREFIX . 'local_scrubtest_tokens ' .
        "(id INTEGER PRIMARY KEY, token TEXT NOT NULL DEFAULT '')");
    $generator->db->exec('CREATE TABLE ' . PREFIX . 'local_scrubtest_secrets (id INTEGER PRIMARY KEY, secret TEXT)');
    $tables = $generator->tables();

    // A name ending in % is a wildcard, so two matching settings test that the scrub clears every match.
    $settings = $declared;
    foreach ($rules['clear_settings'] as [$plugin, $name]) {
        if (str_ends_with($name, '%')) {
            $prefix = substr($name, 0, -1);
            $settings["$plugin/{$prefix}1"] = [$plugin, $prefix . '1'];
            $settings["$plugin/{$prefix}2"] = [$plugin, $prefix . '2'];
        } else {
            $settings["$plugin/$name"] = [$plugin, $name];
        }
    }
    // The scrub also clears every setting on the moodle list in adminpresets/sensiblesettings.
    $randomised = array_column($rules['randomise_settings'], 1);
    $sensiblesettings = setting($generator->db, 'adminpresets', 'sensiblesettings');
    foreach (explode(',', $sensiblesettings) as $entry) {
        [$name, $plugin] = explode('@@', trim($entry));
        if ($plugin == 'none') {
            $plugin = 'core';
        }
        if (!in_array($name, $randomised)) {
            $settings["$plugin/$name"] = [$plugin, $name];
        }
    }
    ksort($settings, SORT_STRING);
    foreach ($settings as [$plugin, $name]) {
        $generator->set_setting($plugin, $name, $generator->fake_secret("setting-$plugin-$name"));
        $expected['clear'][] = [$plugin, $name];
    }

    foreach ($rules['randomise_settings'] as [$plugin, $name]) {
        if ($plugin == 'core') {
            $old = setting($generator->db, 'core', $name);
            $generator->secrets[] = $old;
        } else {
            $old = $generator->fake_secret("renew-$plugin-$name");
            $generator->set_setting($plugin, $name, $old);
        }
        $expected['randomise'][] = [$plugin, $name, $old];
    }

    foreach ($rules['delete_settings'] as [$plugin, $name]) {
        $value = setting($generator->db, $plugin, $name);
        if ($value === null) {
            $generator->set_setting($plugin, $name, $generator->fake_secret("delete-$plugin-$name"));
        } else if (strlen($value) > 16) {
            $generator->secrets[] = $value;
        }
        $expected['delete'][] = [$plugin, $name];
    }

    foreach ($rules['replace_keys'] as [$plugin, $kidname, $keyname]) {
        foreach ([$kidname, $keyname] as $name) {
            $value = setting($generator->db, $plugin, $name);
            if ($value === null) {
                $value = $generator->fake_secret("key-$plugin-$name");
                $generator->set_setting($plugin, $name, $value);
            } else if (strlen($value) > 16) {
                $generator->secrets[] = $value;
            }
            $expected['replace'][] = [$plugin, $name, $value, $name == $keyname];
        }
    }

    $emptytables = $rules['empty_tables'];
    foreach ($rules['empty_plugin_tables'] as $plugintables) {
        $emptytables = array_merge($emptytables, $plugintables);
    }
    foreach ($emptytables as $table) {
        if (!isset($tables[$table])) {
            continue;
        }
        $values = [];
        foreach (array_slice($generator->text_columns($table), 0, 3) as $column) {
            $values[$column] = $generator->fake_secret("row-$table");
        }
        $generator->insert_row($table, $values);
        $expected['empty'][] = $table;
    }

    $columnrules = $rules['clear_columns'];
    foreach ($rules['clear_plugin_columns'] as $plugincolumns) {
        $columnrules = array_merge($columnrules, $plugincolumns);
    }
    foreach ($columnrules as $table => $columns) {
        if (!isset($tables[$table])) {
            continue;
        }
        $have = array_column($generator->columns($table), 'name');
        // A unique index means no two rows may have the same value in that column.
        // Clearing two rows to '' breaks that rule, so the scrub writes scrubbed-<id> instead.
        // The test adds a second row to these columns. One row could never show the clash.
        $rows = 1;
        if (array_intersect($columns, $generator->unique_columns($table))) {
            $rows = 2;
        }
        for ($row = 1; $row <= $rows; $row++) {
            $values = [];
            foreach ($columns as $column) {
                if (in_array($column, $have)) {
                    $values[$column] = $generator->fake_secret("col-$table-$column");
                }
            }
            if ($values) {
                $generator->insert_row($table, $values);
            }
        }
        if ($values) {
            foreach (array_keys($values) as $column) {
                $expected['columns'][] = [$table, $column];
            }
        }
    }

    foreach ($rules['clear_named_values'] as [$table, $namecol, $valuecol, $names]) {
        if (!isset($tables[$table])) {
            continue;
        }
        foreach ($names as $name) {
            $generator->insert_row($table, [$namecol => $name, $valuecol => $generator->fake_secret("named-$table-$name")]);
            $expected['named'][] = [$table, $namecol, $valuecol, $name];
        }
    }

    // Turn the password on for the fake lesson rows.
    $generator->db->exec('UPDATE ' . PREFIX . 'lesson SET usepassword = 1');
    $expected['lessons'] = query_value($generator->db, 'SELECT COUNT(*) FROM ' . PREFIX . 'lesson');

    $adminid = query_value($generator->db, 'SELECT id FROM ' . PREFIX . "user WHERE username = 'admin'");
    foreach ($rules['delete_user_preferences'] as $name) {
        $generator->insert_row('user_preferences', [
            'userid' => $adminid,
            'name' => $name,
            'value' => $generator->fake_secret("preference-$name"),
        ]);
        $expected['preferences'][] = $name;
    }

    // The test adds a second site admin and an ordinary user to the copy.
    // Every account except guest then gets a fake password. After the scrub, each one must be 'password'.
    $secondadminid = $generator->insert_row('user', ['username' => 'secondadmin', 'auth' => 'oidc']);
    $generator->insert_row('user', ['username' => 'student']);
    $generator->set_setting('core', 'siteadmins', "$adminid,$secondadminid");
    $guestid = setting($generator->db, 'core', 'siteguest');
    $expected['accounts'] = [];
    foreach ($generator->db->query('SELECT id, username FROM ' . PREFIX . 'user') as $account) {
        if ($account['id'] == $guestid) {
            continue;
        }
        $hash = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
        $generator->db->prepare('UPDATE ' . PREFIX . 'user SET password = ? WHERE id = ?')->execute([$hash, $account['id']]);
        $generator->secrets[] = $hash;
        $expected['accounts'][] = $account['username'];
    }

    // Add a file record in each file area listed in scrub-rules.php.
    // The scrub must delete all of them, so the files export doesn't include them.
    foreach ($rules['delete_file_areas'] as [$component, $filearea]) {
        if ($filearea == null) {
            $filearea = 'anyarea';
        }
        $generator->insert_row('files', [
            'component' => $component,
            'filearea' => $filearea,
            'filename' => 'file.txt',
            'pathnamehash' => sha1("$component/$filearea"),
        ]);
        $expected['files'][] = [$component, $filearea];
    }

    $expected['siteidentifier'] = setting($generator->db, 'core', 'siteidentifier');
    $expected['rowcounts'] = [];
    foreach (array_keys($generator->tables()) as $table) {
        $expected['rowcounts'][$table] = query_value($generator->db, 'SELECT COUNT(*) FROM ' . PREFIX . $table);
    }
    // Run ANALYZE so the copy has SQLite statistics tables. The scrub must drop them.
    $generator->db->exec('ANALYZE');
    $statistics = "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'sqlite_stat%'";
    $expected['statistics'] = $generator->db->query($statistics)->fetchAll(PDO::FETCH_COLUMN);
    $generator->db->commit();
    $expected['secrets'] = $generator->secrets;
    return $expected;
}

// Each check returns a list of errors found in the file. An empty list means it passed.

/**
 * Checks that every setting with a fake secret is now empty.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_settings_cleared(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['clear'] as [$plugin, $name]) {
        if (!in_array(setting($db, $plugin, $name), [null, ''])) {
            $errors[] = "$plugin/$name not cleared";
        }
    }
    return $errors;
}

/**
 * Checks that every salt and secret has a new random value.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_randomised(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['randomise'] as [$plugin, $name, $old]) {
        $new = setting($db, $plugin, $name);
        if ($new === null || $new === $old || strlen($new) < 40) {
            $errors[] = "$plugin/$name not randomised";
        }
    }
    return $errors;
}

/**
 * Checks that every setting to delete is gone.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_deleted(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['delete'] as [$plugin, $name]) {
        if (setting($db, $plugin, $name) !== null) {
            $errors[] = "$plugin/$name not deleted";
        }
    }
    return $errors;
}

/**
 * Checks that every LTI key is new and is a working private key.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_keys_replaced(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['replace'] as [$plugin, $name, $old, $iskey]) {
        $new = setting($db, $plugin, $name);
        if ($new === null || $new === '' || $new === $old) {
            $errors[] = "$plugin/$name not replaced";
        } else if ($iskey && !@openssl_pkey_get_private($new)) {
            $errors[] = "$plugin/$name is not a private key";
        }
    }
    return $errors;
}

/**
 * Checks that every user preference to delete is gone.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_preferences_deleted(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['preferences'] as $name) {
        $count = query_value($db, 'SELECT COUNT(*) FROM ' . PREFIX . 'user_preferences WHERE name = ?', [$name]);
        if ($count) {
            $errors[] = "$name not deleted";
        }
    }
    return $errors;
}

/**
 * Checks that no lesson asks for a password.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_lesson_passwords_off(PDO $db, array $expected): array {
    $count = query_value($db, 'SELECT COUNT(*) FROM ' . PREFIX . 'lesson WHERE usepassword = 1');
    if ($count) {
        return ["$count lessons still ask for a password"];
    } else {
        return [];
    }
}

/**
 * Checks that every file record to delete is gone.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_files_deleted(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['files'] as [$component, $filearea]) {
        $count = query_value(
            $db,
            'SELECT COUNT(*) FROM ' . PREFIX . 'files WHERE component = ? AND filearea = ?',
            [$component, $filearea]
        );
        if ($count) {
            $errors[] = "$component $filearea file record not deleted";
        }
    }
    return $errors;
}

/**
 * Checks that every SQLite statistics table is gone.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_statistics_dropped(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['statistics'] as $table) {
        $count = query_value($db, "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
        if ($count) {
            $errors[] = "$table not dropped";
        }
    }
    return $errors;
}

/**
 * Checks that every table to empty has no rows.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_tables_empty(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['empty'] as $table) {
        if (query_value($db, 'SELECT COUNT(*) FROM ' . PREFIX . $table)) {
            $errors[] = "$table still has rows";
        }
    }
    return $errors;
}

/**
 * Checks that every secret column and named value is now cleared.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_columns_cleared(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['columns'] as [$table, $column]) {
        $count = query_value($db, 'SELECT COUNT(*) FROM ' . PREFIX . "$table WHERE $column LIKE 'FAKE-SECRET-%'");
        if ($count) {
            $errors[] = "$table.$column still has $count fake secrets";
        }
    }
    foreach ($expected['named'] as [$table, $namecol, $valuecol, $name]) {
        $count = query_value(
            $db,
            'SELECT COUNT(*) FROM ' . PREFIX . "$table WHERE $namecol = ? AND $valuecol <> ''",
            [$name]
        );
        if ($count) {
            $errors[] = "$table $name not cleared";
        }
    }
    return $errors;
}

/**
 * Checks that every account except guest has the password 'password' and the moodle login, and that guest still has 'guest'.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_passwords(PDO $db, array $expected): array {
    $errors = [];
    foreach ($expected['accounts'] as $username) {
        $hash = query_value($db, 'SELECT password FROM ' . PREFIX . 'user WHERE username = ?', [$username]);
        $auth = query_value($db, 'SELECT auth FROM ' . PREFIX . 'user WHERE username = ?', [$username]);
        if ($hash === null) {
            $errors[] = "$username is missing";
        } else if (!password_verify('password', $hash)) {
            $errors[] = "$username password is not 'password'";
        } else if ($auth != 'manual') {
            $errors[] = "$username does not use the moodle login";
        }
    }
    $guesthash = query_value($db, 'SELECT password FROM ' . PREFIX . "user WHERE username = 'guest'");
    if (!password_verify('guest', $guesthash)) {
        $errors[] = "guest password is not 'guest'";
    }
    return $errors;
}

/**
 * Checks that the file has no free pages. A file written by VACUUM INTO has none.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_compact(PDO $db, array $expected): array {
    $free = query_value($db, 'PRAGMA freelist_count');
    if ($free) {
        return ["file has $free free pages"];
    } else {
        return [];
    }
}

/**
 * Checks that the scrub kept what it should keep.
 *
 * - The site identifier is unchanged.
 * - Every table the scrub does not empty has the same number of rows.
 * - SQLite finds no damage in the file.
 *
 * @param PDO $db
 * @param array $expected
 * @return string[]
 */
function check_data_integrity(PDO $db, array $expected): array {
    $errors = [];
    if (setting($db, 'core', 'siteidentifier') !== $expected['siteidentifier']) {
        $errors[] = 'siteidentifier changed';
    }
    foreach ($expected['rowcounts'] as $table => $before) {
        if (in_array($table, $expected['empty']) || in_array($table, TABLES_WITH_ROWS_DELETED)) {
            continue;
        }
        $after = query_value($db, 'SELECT COUNT(*) FROM ' . PREFIX . $table);
        if ($after != $before) {
            $errors[] = "$table had $before rows and now has $after";
        }
    }
    if (query_value($db, 'PRAGMA integrity_check') != 'ok') {
        $errors[] = 'SQLite integrity check failed';
    }
    return $errors;
}

/**
 * Checks that no secret appears anywhere in the bytes of the file.
 *
 * @param string $path
 * @param array $expected
 * @return string[]
 */
function check_bytes(string $path, array $expected): array {
    $data = file_get_contents($path);
    $errors = [];
    foreach ($expected['secrets'] as $secret) {
        if (str_contains($data, $secret)) {
            $errors[] = 'secret found in the bytes of the file: ' . substr($secret, 0, 28) . '...';
        }
    }
    return $errors;
}

/** The checks that read rows through the database. check_bytes reads the file itself and runs separately. */
const ROW_CHECKS = ['check_settings_cleared', 'check_randomised', 'check_deleted', 'check_keys_replaced', 'check_tables_empty',
    'check_columns_cleared', 'check_passwords', 'check_preferences_deleted', 'check_files_deleted',
    'check_statistics_dropped', 'check_lesson_passwords_off'];

/**
 * The scrub deletes the keys in delete_settings from config and config_plugins.
 * It deletes the records in delete_file_areas from files.
 * It deletes the preferences in delete_user_preferences from user_preferences.
 * Because of these deletions, the tables are left out of the row count check in check_data_integrity.
 */
const TABLES_WITH_ROWS_DELETED = ['config', 'config_plugins', 'files', 'user_preferences'];

/** For each row check, the parts of $expected it reports on. Before the scrub, each item there gives one error. */
const CHECK_ITEMS = [
    'check_settings_cleared' => ['clear'],
    'check_randomised' => ['randomise'],
    'check_deleted' => ['delete'],
    'check_keys_replaced' => ['replace'],
    'check_tables_empty' => ['empty'],
    'check_columns_cleared' => ['columns', 'named'],
    'check_preferences_deleted' => ['preferences'],
    'check_passwords' => ['accounts'],
    'check_files_deleted' => ['files'],
    'check_statistics_dropped' => ['statistics'],
    'check_bytes' => ['secrets'],
];

/**
 * Runs every check on a file.
 *
 * @param string $path
 * @param array $expected
 * @return array check name => errors
 */
function run_checks(string $path, array $expected): array {
    $db = open_db($path, true);
    $results = [];
    foreach ([...ROW_CHECKS, 'check_data_integrity', 'check_compact'] as $check) {
        $results[$check] = $check($db, $expected);
    }
    $db = null;
    $results['check_bytes'] = check_bytes($path, $expected);
    return $results;
}

/**
 * Copies a folder and everything in it.
 *
 * @param string $from
 * @param string $to
 */
function copy_folder(string $from, string $to): void {
    mkdir($to, 0755, true);
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($items as $item) {
        $target = $to . '/' . $items->getSubPathname();
        if ($item->isDir()) {
            mkdir($target);
        } else {
            copy($item->getPathname(), $target);
        }
    }
}

/**
 * Copies the scrub into a folder, with a scrub-rules.php written from the given rules.
 *
 * @param string $dir
 * @param array $rules
 * @return string the path of the copied scrub
 */
function copy_scrub(string $dir, array $rules): string {
    mkdir($dir, 0700);
    copy(SCRUB, "$dir/scrub-snapshot.php");
    file_put_contents("$dir/scrub-rules.php", "<?php\ndefined('MOODLE_INTERNAL') || die();\nreturn " .
        var_export($rules, true) . ";\n");
    return "$dir/scrub-snapshot.php";
}

/**
 * Removes a folder.
 *
 * @param string $dir
 */
function remove_folder(string $dir): void {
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

$failures = [];

/**
 * Prints PASS or FAIL with the label, and records each failure.
 *
 * @param bool $cond
 * @param string $label
 */
function expect(bool $cond, string $label): void {
    global $failures;
    if ($cond) {
        echo "PASS $label\n";
    } else {
        echo "FAIL $label\n";
        $failures[] = $label;
    }
}

$opts = getopt('', ['php:', 'moodle:', 'input:', 'workdir:']);
if (empty($opts['moodle']) || empty($opts['input'])) {
    fwrite(STDERR, "usage: php test_scrub.php --moodle=<moodle-dir> --input=<install.sq3> [--php=<php>] " .
        "[--workdir=<dir>]\n");
    exit(1);
}
if (isset($opts['php'])) {
    $php = $opts['php'];
} else {
    $php = PHP_BINARY;
}
$moodle = rtrim($opts['moodle'], '/');
$input = $opts['input'];
$madework = false;
if (isset($opts['workdir'])) {
    $work = $opts['workdir'];
    if (!is_dir($work) && !mkdir($work, 0700, true)) {
        fwrite(STDERR, "$work could not be created\n");
        exit(1);
    }
} else {
    $work = sys_get_temp_dir() . '/scrub-test-' . bin2hex(random_bytes(6));
    mkdir($work, 0700);
    $madework = true;
}
$work = realpath($work);

// Copy the fake plugin into the moodle folder for the length of the test.
// A copy left behind by a stopped run is removed first.
// The copy is removed again when the test ends, whether it passes or fails.
$fakeplugindir = "$moodle/local/scrubtest";
if (file_exists($fakeplugindir)) {
    remove_folder($fakeplugindir);
}
copy_folder(__DIR__ . '/fixtures/local_scrubtest', $fakeplugindir);
register_shutdown_function('remove_folder', $fakeplugindir);

// The plugin rules in scrub-rules.php only run for a plugin that is installed.
// The only installed plugin in the test copy is the fake plugin local_scrubtest.
// Add rules for its two tables, and write them to a copy of scrub-rules.php in the work folder.
$rules = load_rules();
$rules['empty_plugin_tables']['local_scrubtest'] = ['local_scrubtest_tokens'];
$rules['clear_plugin_columns']['local_scrubtest'] = ['local_scrubtest_secrets' => ['secret']];
$scrub = copy_scrub("$work/build", $rules);
$declared = declared_password_settings($moodle);
expect(count($declared) >= 15, 'found ' . count($declared) . ' password settings in the moodle code');

// Check that every setting named in scrub-rules.php exists in the code of its plugin.
// A name with a typo matches no setting. The real setting stays in the snapshot.
foreach ([...$rules['clear_settings'], ...$rules['randomise_settings'], ...$rules['delete_settings']] as $rule) {
    [$plugin, $name] = $rule;
    $folder = plugin_folder($moodle, $plugin);
    if ($plugin == 'core' || $folder === null) {
        continue;
    }
    $name = rtrim($name, '%');
    expect(setting_in_code($folder, $name), "$plugin/$name is a setting in the code of $plugin");
}

$infile = "$work/in.sq3";
copy($input, $infile);
$expected = generate_secrets($infile, $rules, $declared);
expect(count($expected['statistics']) > 0, 'ANALYZE created a statistics table');
expect($expected['lessons'] > 0, 'the copy has a lesson with a password to turn off');
$infilesha = hash_file('sha256', $infile);
echo 'checking ' . count($expected['secrets']) . ' secrets in ' . count($expected['clear']) . ' settings, ' .
    count($expected['empty']) . ' tables and ' . count($expected['columns']) . " columns\n";

// Run the checks on the copy before the scrub.
// The fake secrets are still in it, so every check should report errors.
// A check that reports no errors here is broken, and the test marks it FAIL.
// check_data_integrity and check_compact do not look for secrets and are skipped.
foreach (run_checks($infile, $expected) as $name => $errors) {
    if (isset(CHECK_ITEMS[$name])) {
        $items = 0;
        foreach (CHECK_ITEMS[$name] as $part) {
            $items += count($expected[$part]);
        }
        $count = count($errors);
        expect($count == $items, "$name reports an error for every item on the unscrubbed copy ($count of $items)");
    } else if (!in_array($name, ['check_data_integrity', 'check_compact'])) {
        expect((bool)$errors, "$name fails on the unscrubbed copy");
    }
}

// Run the scrub on the copy with the fake secrets.
// It must exit 0, leave the copy unchanged, remove its config.php and print no secret.
// Then every check must pass on the scrubbed file.
$outfile = "$work/out.sq3";
[$code, $stdout, $stderr] = run_scrub($php, $scrub, $moodle, $infile, $outfile, $work);
$label = 'scrub exits 0';
if ($code != 0) {
    $label .= " (got $code: " . substr(trim($stderr), -300) . ')';
}
expect($code == 0, $label);
expect(hash_file('sha256', $infile) === $infilesha, 'input file unchanged');
expect(!file_exists("$moodle/config.php"), 'config.php removed from the moodle folder');
expect(!str_contains($stdout . $stderr, 'FAKE-SECRET-'), 'scrub report shows no secret');
if ($code == 0) {
    foreach (run_checks($outfile, $expected) as $name => $errors) {
        $label = "$name passes on the scrubbed copy";
        if ($errors) {
            $label .= ': ' . implode('; ', array_slice($errors, 0, 3));
        }
        expect(!$errors, $label);
    }
}

// Run the scrub again with relative paths, from inside the work folder.
// moodles lib/setup.php changes the current working directory.
// The scrub makes every path a full path first. This run checks that still works.

// The moodle-link folder is a link to the moodle folder, so it can be named with a relative path.
symlink(realpath($moodle), "$work/moodle-link");
[$code, , $stderr] = run_command([$php, $scrub, 'moodle-link', $infile, 'relative.sq3'], $work, $work);
$label = 'scrub works with relative paths';
if ($code != 0) {
    $label .= " (got $code: " . substr(trim($stderr), -300) . ')';
}
expect($code == 0 && file_exists("$work/relative.sq3"), $label);
expect(!file_exists("$moodle/config.php"), 'config.php removed from the moodle folder after relative paths');

// The file relative.sq3 is the output of this run only.
unlink("$work/moodle-link");
if (file_exists("$work/relative.sq3")) {
    unlink("$work/relative.sq3");
}

// The check_data_integrity function must fail on a copy with a changed site identifier.
$broken = "$work/broken.sq3";
copy($infile, $broken);
$db = open_db($broken);
$db->exec('UPDATE ' . PREFIX . "config SET value = 'changed' WHERE name = 'siteidentifier'");
$db = null;
expect((bool)run_checks($broken, $expected)['check_data_integrity'], 'check_data_integrity fails on a changed siteidentifier');

// The check_compact function must fail on a copy with free pages left by deleted rows.
$holey = "$work/holey.sq3";
copy($infile, $holey);
$db = open_db($holey);
$db->exec('DELETE FROM ' . PREFIX . 'config_log');
$db = null;
expect((bool)run_checks($holey, $expected)['check_compact'], 'check_compact fails on a file with free pages');

// The scrub must refuse bad input. Refusals before moodle loads exit with 1. Refusals after it loads exit with 2.
[$code, , $stderr] = run_scrub($php, $scrub, $moodle, $infile, $outfile, $work);
expect($code == 1 && str_contains($stderr, 'already exists'), 'refuses an existing output file');
[$code] = run_command([$php, $scrub, $moodle], $work);
expect($code == 1, 'refuses missing arguments');
[$code] = run_scrub($php, $scrub, $work, $infile, "$work/x.sq3", $work);
expect($code == 1, 'refuses a folder that is not a moodle folder');
file_put_contents("$moodle/config.php", "<?php // test\n");
try {
    [$code, , $stderr] = run_scrub($php, $scrub, $moodle, $infile, "$work/y.sq3", $work);
    $label = 'refuses a moodle folder that already has a config.php';
    expect($code == 1 && str_contains($stderr, 'already has a config.php'), $label);
} finally {
    unlink("$moodle/config.php");
}
// A plugin in the snapshot with no code in the moodle folder.
$missingplugin = "$work/missingplugin.sq3";
copy($infile, $missingplugin);
$db = open_db($missingplugin);
$db->exec('INSERT INTO ' . PREFIX . "config_plugins (plugin, name, value) VALUES ('local_scrubmissing', 'version', '2026121500')");
$db = null;
[$code, , $stderr] = run_scrub($php, $scrub, $moodle, $missingplugin, "$work/z.sq3", $work);
expect(
    $code == 2 && str_contains($stderr, 'local_scrubmissing is in the snapshot but not in'),
    'refuses a plugin that is in the snapshot but not in the moodle folder'
);

// Misspelt names in scrub-rules.php.
$misspelt = $rules;
$misspelt['empty_tables'][] = 'sesions';
$misspeltscrub = copy_scrub("$work/build-table", $misspelt);
[$code, , $stderr] = run_scrub($php, $misspeltscrub, $moodle, $infile, "$work/z.sq3", $work);
expect($code == 2 && str_contains($stderr, 'sesions is in scrub-rules.php'), 'refuses a misspelt moodle table');

$misspelt = $rules;
$misspelt['empty_plugin_tables']['local_scrubtest'][] = 'local_scrubtest_tokenz';
$misspeltscrub = copy_scrub("$work/build-plugin-table", $misspelt);
[$code, , $stderr] = run_scrub($php, $misspeltscrub, $moodle, $infile, "$work/z.sq3", $work);
expect($code == 2 && str_contains($stderr, 'local_scrubtest_tokenz is in scrub-rules.php'), 'refuses a misspelt plugin table');

$misspelt = $rules;
$misspelt['clear_columns']['user'][] = 'secrett';
$misspeltscrub = copy_scrub("$work/build-column", $misspelt);
[$code, , $stderr] = run_scrub($php, $misspeltscrub, $moodle, $infile, "$work/z.sq3", $work);
expect($code == 2 && str_contains($stderr, 'user.secrett is in scrub-rules.php'), 'refuses a misspelt column');

expect(
    !file_exists("$work/x.sq3") && !file_exists("$work/y.sq3") && !file_exists("$work/z.sq3"),
    'no output after a refusal'
);
$leftovers = [];
foreach (scandir($work) as $name) {
    if (str_starts_with($name, 'scrub-snapshot-')) {
        $leftovers[] = $name;
    }
}
expect(!$leftovers, 'no working folders left behind [' . implode(', ', $leftovers) . ']');

if ($failures) {
    echo "\nFAILED: " . count($failures) . " tests\n";
    echo "The test files are kept in $work\n";
    exit(1);
} else {
    echo "\nALL PASSED\n";
    if ($madework) {
        remove_folder($work);
    }
    exit(0);
}
