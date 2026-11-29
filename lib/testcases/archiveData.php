<?php
/**
 * TestLink Open Source Project - http://testlink.sourceforge.net/
 * This script is distributed under the GNU General Public License 2 or later.
 *
 * @filesource  archiveData.php
 *
 * @internal legacy deep-link closed by the #1536 modernization parity pass:
 *   the 'Archive Data (keep data)' / test case version archive toggle is now
 *   hosted by the modern Test Case Editor (gui/templates/testcases/tcEdit.html)
 *   backed by the testcases BFF. Legacy accounts that deep-link here land on
 *   the modern editor panel for the requested test case. The retired
 *   edit=testproject branch is routed to projects/projectInfoView.html (#999).
 */

// #999: the retired edit=testproject branch used to render the legacy
// test-project container viewer. Its modern twin is projectInfoView.html
// (not the test case editor), which also hosts the operations panel, import,
// export and test-spec document launchers from gaps #994-#997.
if (($_REQUEST['edit'] ?? '') === 'testproject') {
  $tprojectID = intval($_REQUEST['id'] ?? $_REQUEST['tproject_id'] ?? $_REQUEST['tprojectID'] ?? 0);
  // Legacy EP() (gui/javascript/testlink_library.js) still deep-links here
  // with print_scope=test_specification. Keep the print intent: the modern
  // twin is printTestDoc.html, also used by projectInfoView.html (#997).
  if (($_REQUEST['print_scope'] ?? '') === 'test_specification') {
    $format = isset($_REQUEST['format']) ? intval($_REQUEST['format']) : 0;
    header('Location: /gui/templates/testcases/printTestDoc.html?action=print' .
           '&type=testspec&level=testproject&allOptionsOn=1' .
           '&id=' . $tprojectID . '&tproject_id=' . $tprojectID . '&format=' . $format);
    exit;
  }
  header('Location: /gui/templates/projects/projectInfoView.html?tproject_id=' . $tprojectID);
  exit;
}

// Route remaining (test case) deep-links to the modern twin, preserving the
// deep-link target identity.
header('Location: /gui/templates/testcases/tcEdit.html?doAction=edit&tcase_id=' .
       intval($_REQUEST['id'] ?? $_REQUEST['tcase_id'] ?? 0) .
       '&tproject_id=' . intval($_REQUEST['tproject_id'] ?? 0) .
       '&tplan_id=' . intval($_REQUEST['tplan_id'] ?? 0));
exit;
