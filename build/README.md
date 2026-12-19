# Snapshot build

## scrub-snapshot.php
Removes secrets from a moodle SQLite snapshot before it is published.

```sh
php scrub-snapshot.php <moodle-dir> <in.sq3> <out.sq3>
```

- `<moodle-dir>` is a moodle code folder with the playgrounds SQLite driver files and the same plugins as the snapshot.
  It must have no `config.php`, because the scrub writes one there while it runs.
- `<in.sq3>` is the snapshot to scrub. It is not changed.
- `<out.sq3>` is where the result is written. It must not exist.
- The result is written with the SQLite specific `VACUUM INTO`, which leaves no deleted values in the file. A copy of
  the working file would still hold them.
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
version, or if `scrub-rules.php` names a table or column that the snapshot lacks. Rules for a plugin that is not
installed are skipped.

Everything else is kept, including messages, the site identifier and the admin account.

A secret that is not a password setting and is not in `scrub-rules.php` is published. Add new plugin secrets to the
rules file.

## Tests
```sh
php tests/test_scrub.php --moodle=<moodle-dir> --input=<install.sq3> [--php=<php>] [--workdir=<dir>]
```

The test writes a fake secret for every rule and every password setting declared in the moodle code into a copy of
the snapshot. It runs the scrub, then checks that each fake secret is gone, as rows and as bytes anywhere in the file.
It also checks that every table the scrub should not empty keeps its rows, that the file has no free pages, and that
the scrub refuses bad input.

Before the scrub, the test runs the checks on the copy. The fake secrets are still in it, so every check should report
an error for every item it checks. A check that reports fewer is broken, and the test marks it FAIL.

While it runs, the test copies a fake plugin, `tests/fixtures/local_scrubtest`, into `<moodle-dir>/local/scrubtest`
and removes it at the end. The plugin declares one password setting of each kind and has two tables. That lets the
test check the plugin rules on a plugin that is installed.

- `--moodle` is a moodle folder set up as for the scrub.
- `--input` is the snapshot to test with, such as the playgrounds `install.sq3`.
- `--php` is the PHP that runs the scrub. It defaults to the PHP running the tests. Both need `pdo_sqlite` and `openssl`.
- `--workdir` is where the test keeps its files. It defaults to a new temporary folder.
