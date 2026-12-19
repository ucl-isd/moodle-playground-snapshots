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
 * One password setting of each kind, for tests/test_scrub.php to fill with fake secrets.
 *
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_scrubtest', 'Scrub test');
    $settings->add(new admin_setting_configpasswordunmask('local_scrubtest/password', 'Password', '', ''));
    $settings->add(new admin_setting_configpasswordunmask_with_advanced(
        'local_scrubtest/advancedpassword',
        'Password with an advanced flag',
        '',
        ['value' => '', 'adv' => false]
    ));
    $settings->add(new admin_setting_encryptedpassword('local_scrubtest/encryptedpassword', 'Encrypted password', ''));
    $ADMIN->add('localplugins', $settings);
}
