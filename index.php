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
 * A report to display the all backup files on the site.
 *
 * @package    report_allbackups
 * @copyright  2020 Catalyst IT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use ZipStream\ZipStream;

require_once('../../config.php');
require_once($CFG->libdir . '/adminlib.php');

// Get all the required parameters.
$delete = optional_param('delete', '', PARAM_TEXT);
$filename = optional_param('filename', '', PARAM_TEXT);
$deleteselected = optional_param('deleteselectedfiles', '', PARAM_TEXT);
$downloadselected = optional_param('downloadallselectedfiles', '', PARAM_TEXT);
$fileids = optional_param('fileids', '', PARAM_TEXT);
$currenttab = optional_param('tab', 'core', PARAM_TEXT);
// Records per page, defaults to 20, 0 means show all.
$perpage = optional_param('perpage', 20, PARAM_INT);

admin_externalpage_setup('reportallbackups', '', ['tab' => $currenttab], '', ['pagelayout' => 'report']);

$backupdest = get_config('backup', 'backup_auto_destination');
if (empty($backupdest) && $currenttab == 'autobackup') {
    throw new moodle_exception("autobackupnotset", "report_allbackups");
}

$context = context_system::instance();
if (has_capability('report/allbackups:delete', $context)) {
    // Delete action.
    if (!empty($deleteselected) || !empty($delete)) {
        if (empty($fileids)) {
            $fileids = [];
            // First time form submit - get list of ids from checkboxes or from single delete action.
            if (!empty($delete)) {
                // This is a single delete action.
                $fileids[] = $delete;
            } else {
                // Get list of ids from checkboxes.
                $post = data_submitted();
                if ($currenttab == "autobackup") {
                    foreach ($post as $k => $v) {
                        if (preg_match('/^item(.*)/', $k, $m)) {
                            $fileids[] = $v; // Use value (filename) in array.
                        }
                    }
                } else {
                    foreach ($post as $k => $v) {
                        if (preg_match('/^item(\d+)$/', $k, $m)) {
                            $fileids[] = $m[1];
                        }
                    }
                }
            }
            // Display confirmation box - are you really sure you want to delete this file?
            echo $OUTPUT->header();
            $params = ['deleteselectedfiles' => 1, 'confirm' => 1, 'fileids' => implode(',', $fileids), 'tab' => $currenttab];
            $deleteurl = new moodle_url($PAGE->url, $params);
            $numfiles = count($fileids);
            echo $OUTPUT->confirm(
                get_string('areyousurebulk', 'report_allbackups', $numfiles),
                $deleteurl,
                $CFG->wwwroot . '/report/allbackups/index.php'
            );

            echo $OUTPUT->footer();
            exit;
        } else if (optional_param('confirm', false, PARAM_BOOL) && confirm_sesskey()) {
            $count = 0;
            $fileids = explode(',', $fileids);
            foreach ($fileids as $id) {
                if ($currenttab == 'autobackup') {
                    // Check nothing weird passed in filename - protect against directory traversal etc.
                    // Check to make sure this is an mbz file.
                    if (
                        $id == clean_param($id, PARAM_FILE) &&
                        pathinfo($id, PATHINFO_EXTENSION) == 'mbz' &&
                        is_readable($backupdest . '/' . $id)
                    ) {
                        unlink($backupdest . '/' . $id);
                        $event = \report_allbackups\event\autobackup_deleted::create([
                            'context' => context_system::instance(),
                            'objectid' => null,
                            'other' => ['filename' => $id]]);
                        $event->trigger();
                        $count++;
                    } else {
                        \core\notification::add(get_string('couldnotdeletefile', 'report_allbackups', $id));
                    }
                } else {
                    $fs = new file_storage();
                    $file = $fs->get_file_by_id((int)$id);
                    $fileext = pathinfo($file->get_filename(), PATHINFO_EXTENSION);
                    // Make sure the file exists, and it is a backup file we are deleting.
                    if (!empty($file) && $fileext == 'mbz') {
                        $file->delete();
                        $event = \report_allbackups\event\backup_deleted::create([
                            'context' => context::instance_by_id($file->get_contextid()),
                            'objectid' => $file->get_id(),
                            'other' => ['filename' => $file->get_filename()]]);
                        $event->trigger();
                        $count++;
                    } else {
                        \core\notification::add(get_string('couldnotdeletefile', 'report_allbackups', $id));
                    }
                }
            }
            \core\notification::add(get_string('filesdeleted', 'report_allbackups', $count), \core\notification::SUCCESS);
        }
    }
}

// Triggers when "Download all select files" is clicked.
if (!empty($downloadselected) && confirm_sesskey()) {
    if (empty($fileids)) {
        $fileids = [];
        // Raise memory limit - each file is loaded in PHP memory, so this much be larger than the largest backup file.
        raise_memory_limit(MEMORY_HUGE);

        // Initialize zip for saving multiple selected files at once with ANSSI format filename.
        // Format: YYYY-MM-DD_HHMMSS_all-backups.zip for enhanced traceability.
        $timestamp = date('Y-m-d_His');
        $zipname = clean_filename($timestamp . '-all_backups.zip');
        $zip = new ZipStream(
            outputName: $zipname,
            sendHttpHeaders: true,
        );

        // Get list of ids from the checked checkboxes.
        $post = data_submitted();

        if ($currenttab == 'autobackup') {
            // Get list of names from the checked backups.
            foreach ($post as $k => $v) {
                if (preg_match('/^item(.*)/', $k, $m)) {
                    $fileids[] = $v; // Use value (filename) in array.
                }
            }

            // Check nothing weird passed in filename - protect against directory traversal etc.
            // Check to make sure this is an mbz file.
            foreach ($fileids as $filename) {
                if (
                    $filename == clean_param($filename, PARAM_FILE) &&
                    pathinfo($filename, PATHINFO_EXTENSION) == 'mbz' &&
                    is_readable($backupdest . '/' . $filename)
                ) {
                        $file = $backupdest . '/' . $filename;
                        $filecontents = file_get_contents($file, FILE_USE_INCLUDE_PATH);
                        $zip->addFile($filename, $filecontents);
                } else {
                    \core\notification::add(get_string('couldnotdownloadfile', 'report_allbackups'));
                }
            }
        } else {
            // Get list of ids from the checked backups.
            foreach ($post as $k => $v) {
                if (preg_match('/^item(\d+)$/', $k, $m)) {
                    $fileids[] = $m[1];
                }
            }

            // Check nothing weird passed in filename - protect against directory traversal etc.
            // Check to make sure this is an mbz file.
            foreach ($fileids as $id) {
                // Translate the file id into file name / contents.
                $fs = new file_storage();
                $file = $fs->get_file_by_id((int)$id);
                $fileext = pathinfo($file->get_filename(), PATHINFO_EXTENSION);

                // Make sure the file exists, and it is a backup file we are downloading.
                if (!empty($file) && $fileext == 'mbz') {
                    $zip->addFile($file->get_filename(), $file->get_content());
                } else {
                    \core\notification::add(get_string('couldnotdownloadfile', 'report_allbackups'));
                }
            }
        }
        $zip->finish();
        exit;
    }
}

// Setup filter arrays for different tabs.
if ($currenttab == 'autobackup') {
    $filters = ['filename' => 0, 'timecreated' => 0];
} else {
    $filters = ['filename' => 0, 'realname' => 0, 'suspended' => 0, 'coursecategory' => 0, 'filearea' => 0, 'timecreated' => 0];
}

// Initialize appropriate table based on current tab.
if ($currenttab == 'autobackup') {
    $table = new \report_allbackups\output\autobackups_table('autobackups');
} else {
    $table = new \report_allbackups\output\allbackups_table('allbackups');
    $table->define_baseurl($PAGE->url);
}

$ufiltering = new \report_allbackups\output\filtering($filters, $PAGE->url);
if (!$table->is_downloading()) {
    // Only print headers if not asked to download data
    // Print the page header.
    $PAGE->set_title(get_string('pluginname', 'report_allbackups'));
    echo $OUTPUT->header();

    if (!empty(get_config('backup', 'backup_auto_destination'))) {
        $row = $tabs = [];
        $row[] = new tabobject(
            'core',
            $CFG->wwwroot . '/report/allbackups',
            get_string('standardbackups', 'report_allbackups')
        );
        $row[] = new tabobject(
            'autobackup',
            $CFG->wwwroot . '/report/allbackups/index.php?tab=autobackup',
            get_string('autobackup', 'report_allbackups')
        );
        $tabs[] = $row;
        print_tabs($tabs, $currenttab);
    }
    if ($currenttab == 'autobackup') {
        echo $OUTPUT->box(get_string('autobackup_description', 'report_allbackups'));
    } else {
        echo $OUTPUT->box(get_string('plugindescription', 'report_allbackups'));
    }
    $ufiltering->display_add();
    $ufiltering->display_active();

    // Setup records per page selector and its options.
    $perpageoptions = [
        10 => 10,
        20 => 20,
        50 => 50,
        100 => 100,
        200 => 200,
        500 => 500,
        0 => get_string('all'),
    ];

    echo '<form action="index.php" method="post" id="allbackupsform">';
    echo html_writer::start_div();
    echo html_writer::tag('input', '', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::tag('input', '', ['type' => 'hidden', 'name' => 'returnto', 'value' => s($PAGE->url->out(false))]);
    echo html_writer::tag('input', '', ['type' => 'hidden', 'name' => 'tab', 'value' => $currenttab]);
} else {
    // Trigger downloaded event.
    $event = \report_allbackups\event\report_downloaded::create();
    $event->trigger();
}

// Adjust pagination for table display.
$perpageval = ($perpage == 0) ? 999999 : $perpage;

if ($currenttab == 'autobackup') {
    // Get list of files from backup.
    $table->pagesize($perpageval, 999999);
    $table->adddata($ufiltering);
} else {
    // Setup SQL query for standard backups.
    [$extrasql, $params] = $ufiltering->get_sql_filter();
    $fields = 'f.id, f.contextid, f.component, f.filearea, f.filename, f.userid, f.filesize, f.timecreated, f.filepath, f.itemid';
    $fields .= \core_user\fields::for_name()->get_sql('u')->selects;

    $from = '{files} f JOIN {user} u on u.id = f.userid';
    if (strpos($extrasql, 'c.category') !== false) {
        // Category filter included, Join with course table.
        $from .= ' JOIN {context} cx ON cx.id = f.contextid AND cx.contextlevel = ' . CONTEXT_COURSE .
                 ' JOIN {course} c ON c.id = cx.instanceid';
    }
    $config = get_config('report_allbackups');
    $components = !empty($config->components) ? $config->components : 'backup,user';
    $fileareas = !empty($config->fileareas) ? $config->fileareas : 'activity,automated,backup,course,private';
    $componentslist = explode(',', $components);
    $fileareaslist = explode(',', $fileareas);
    [$insqlcomp, $inparamscomp] = $DB->get_in_or_equal($componentslist, SQL_PARAMS_NAMED, 'comp_');
    [$insqlarea, $inparamsarea] = $DB->get_in_or_equal($fileareaslist, SQL_PARAMS_NAMED, 'filearea_');

    $where = "f.mimetype = 'application/vnd.moodle.backup' AND f.component $insqlcomp AND f.filearea $insqlarea";
    if (!empty($extrasql)) {
        $where .= " and " . $extrasql;
    }

    $params = array_merge($params, $inparamscomp, $inparamsarea);

    $table->set_sql($fields, $from, $where, $params);
    $table->out($perpageval, true);
}

if (!$table->is_downloading()) {
    // Display delete and download buttons.
    echo html_writer::tag('input', "", ['name' => 'deleteselectedfiles', 'type' => 'submit',
        'id' => 'deleteallselected', 'class' => 'btn btn-secondary',
        'value' => get_string('deleteselectedfiles', 'report_allbackups')]);
    echo html_writer::tag('input', "", ['name' => 'downloadallselectedfiles', 'style' => 'margin: 10px', 'type' => 'submit',
        'id' => 'downloadallselected', 'class' => 'btn btn-secondary',
        'value' => get_string('downloadallselectedfiles', 'report_allbackups')]);

    echo html_writer::end_div();
    echo html_writer::end_tag('form');

    $perpageselect = new single_select($PAGE->url, 'perpage', $perpageoptions, $perpage, null);
    $perpageselect->set_label(get_string('listperpage', 'report_allbackups'));

    // Display records per page selector.
    echo html_writer::div($OUTPUT->render($perpageselect), 'perpagecombobox');

    // Trigger the report viewed event.
    $event = \report_allbackups\event\report_viewed::create();
    $event->trigger();

    echo $OUTPUT->footer();
}
