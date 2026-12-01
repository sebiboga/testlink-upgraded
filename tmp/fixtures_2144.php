<?php
// Re-runnable fixture for issue #2144 (test plan execution heatmap).
// Run from repo root: php tmp/fixtures_2144.php
require_once('config.inc.php');
require_once('common.php');
require_once('testplan.class.php');
require_once('testproject.class.php');
require_once('testsuite.class.php');
require_once('testcase.class.php');

$db = new database(DB_TYPE);
doDBConnect($db);
$t = tlObjectWithDB::getDBTables(array(
    'nodes_hierarchy', 'testprojects', 'testplans', 'builds', 'executions',
));

$old = $db->get_recordset(
    "SELECT id FROM {$t['nodes_hierarchy']} WHERE name = 'EHM2144' AND node_type_id = 1");
foreach ((array)$old as $row) {
    $pid = intval($row['id']);
    $db->exec_query("DELETE e FROM {$t['executions']} e JOIN {$t['testplans']} p" .
        " ON p.id = e.testplan_id WHERE p.testproject_id = " . $pid);
    $db->exec_query("DELETE FROM {$t['builds']} WHERE testproject_id = " . $pid);
    $tp = new testproject($db);
    $tp->delete($pid, 1);
}

$projectMgr = new testproject($db);
$suiteMgr = new testsuite($db);
$caseMgr = new testcase($db);

$item = new stdClass();
$item->name = 'EHM2144';
$item->prefix = 'EHM';
$item->notes = 'fixture for #2144 execution heatmap';
$item->color = '';
$item->active = 1;
$item->is_public = 1;
$opts = new stdClass();
$opts->requirementsEnabled = 0;
$opts->testPriorityEnabled = 1;
$opts->automationEnabled = 0;
$opts->inventoryEnabled = 0;
$opts->platformsEnabled = 0;
$opts->testcasecfEnabled = 0;
$opts->requirementcfEnabled = 0;
$item->options = $opts;
$projectId = intval($projectMgr->create($item));
$projectMgr->setActive($projectId);

$planId = intval((new testplan($db))->create('EHM Plan', 'plan for #2144', $projectId));
$suiteId = intval($suiteMgr->create($projectId, 'EHM Suite', 'heatmap suite')['id']);

function ehmCase($mgr, $suiteId, $name)
{
    $step = new stdClass();
    $step->step_number = 1;
    $step->actions = 'run the case';
    $step->expected_results = 'expected result';
    $step->execution_type = TESTCASE_EXECUTION_TYPE_MANUAL;
    $ret = $mgr->create($suiteId, $name, 'summary for ' . $name, '', array($step), 1,
        '', testcase::DEFAULT_ORDER, testcase::AUTOMATIC_ID,
        TESTCASE_EXECUTION_TYPE_MANUAL, 2);
    if (!$ret['status_ok'] || $ret['id'] <= 0) {
        die("testcase create failed: $name\n");
    }
    return intval($ret['tcversion_id']);
}

$versions = array();
for ($i = 1; $i <= 4; $i++) {
    $versions[] = ehmCase($caseMgr, $suiteId, 'EHM case ' . $i);
}

$db->exec_query("INSERT INTO {$t['builds']} (testproject_id, name, notes, active, is_open," .
    " author_id, creation_ts) VALUES (" . $projectId . ",'EHM Build 1','fixture',1,1,1,NOW())");
$rs = $db->get_recordset("SELECT id FROM {$t['builds']} WHERE testproject_id = " .
    $projectId . " AND name = 'EHM Build 1'");
$build1 = intval($rs[0]['id']);
$db->exec_query("INSERT INTO {$t['builds']} (testproject_id, name, notes, active, is_open," .
    " author_id, creation_ts) VALUES (" . $projectId . ",'EHM Build 2','fixture',1,0,1,NOW())");
$rs = $db->get_recordset("SELECT id FROM {$t['builds']} WHERE testproject_id = " .
    $projectId . " AND name = 'EHM Build 2'");
$build2 = intval($rs[0]['id']);

$now = time();
$rows = array();
// dayOffset, hour, status, tcversion index, build
$spec = array(
    array(1, 9, 'p', 0, $build1), array(1, 10, 'p', 1, $build1),
    array(1, 14, 'f', 2, $build1), array(2, 9, 'p', 0, $build2),
    array(3, 11, 'b', 3, $build1), array(3, 11, 'p', 0, $build1),
    array(4, 16, 'p', 1, $build2), array(5, 9, 'f', 2, $build1),
    array(6, 13, 'p', 3, $build2), array(7, 10, 'p', 0, $build1),
    array(8, 10, 'p', 1, $build1), array(9, 15, 'f', 2, $build2),
    array(10, 9, 'p', 3, $build1), array(11, 9, 'p', 0, $build2),
    array(12, 17, 'b', 1, $build1), array(13, 12, 'p', 2, $build2),
    array(14, 10, 'p', 3, $build1), array(15, 10, 'p', 0, $build1),
    array(16, 18, 'f', 1, $build2), array(17, 9, 'p', 2, $build1),
    array(18, 11, 'p', 3, $build2), array(19, 14, 'p', 0, $build1),
    array(20, 9, 'b', 1, $build1), array(21, 9, 'p', 2, $build2),
    array(22, 13, 'p', 3, $build1), array(23, 10, 'p', 0, $build2),
    array(24, 10, 'f', 1, $build1), array(25, 16, 'p', 2, $build2),
    array(26, 9, 'p', 3, $build1), array(27, 9, 'p', 0, $build1),
);
$n = 0;
foreach ($spec as $s) {
    $ts = date('Y-m-d H:i:s', $now - ($s[0] * 86400) + ($s[1] - 9) * 3600);
    $db->exec_query("INSERT INTO {$t['executions']} (build_id, tester_id, execution_ts," .
        " status, testplan_id, tcversion_id, tcversion_number, platform_id," .
        " execution_type, execution_duration, notes) VALUES (" .
        intval($s[4]) . ",1,'" . $ts . "','" . $s[2] . "'," . $planId . "," .
        intval($versions[$s[3]]) . ",1,0,1,1.5,'fixture run')");
    $n++;
}

$hash = password_hash('norights', PASSWORD_DEFAULT);
$db->exec_query("INSERT INTO users " .
    "(login,password,role_id,email,first,last,locale,default_testproject_id,active,cookie_string,auth_method) " .
    "VALUES ('ehmnorights','" . $hash . "',3,'ehm@no.local','No','Rights','en_GB',0,1," .
    "'ck_ehm_norights','DB') ON DUPLICATE KEY UPDATE password=VALUES(password)," .
    "role_id=3,active=1,auth_method='DB'");

echo "project=$projectId plan=$planId suite=$suiteId build1=$build1 build2=$build2 executions=$n\n";
echo "versions=" . json_encode($versions) . "\n";
