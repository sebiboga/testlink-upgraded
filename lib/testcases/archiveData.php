<?php
if (($_REQUEST['edit'] ?? '') === 'testproject') {
  $tprojectID = intval($_REQUEST['id'] ?? $_REQUEST['tproject_id'] ?? $_REQUEST['tprojectID'] ?? 0);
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

$params = array(
  'tproject_id' => intval($_REQUEST['tproject_id'] ?? $_REQUEST['tprojectID'] ?? 0),
  'tcase_id' => intval($_REQUEST['id'] ?? $_REQUEST['tcase_id'] ?? 0)
);
foreach (array('version_id', 'tplan_id', 'show_mode') as $key) {
  if (isset($_REQUEST[$key])) { $params[$key] = intval($_REQUEST[$key]); }
}
header('Location: /gui/templates/testcases/archiveData.html?' . http_build_query($params));
exit;
