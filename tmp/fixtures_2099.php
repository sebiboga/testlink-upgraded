<?php
// Re-runnable fixture for issue #2099 (test case keyword coverage).
// Run from repo root: php tmp/fixtures_2099.php
require_once('config.inc.php');
require_once('common.php');

$db = new database(DB_TYPE);
doDBConnect($db);
$t = tlObjectWithDB::getDBTables(array(
    'nodes_hierarchy', 'testprojects', 'keywords', 'testcase_keywords',
));

$old = $db->get_recordset(
    "SELECT id FROM {$t['nodes_hierarchy']} WHERE name = 'TKC2099' AND node_type_id = 1");
foreach ((array)$old as $row) {
    $pid = intval($row['id']);
    $db->exec_query("DELETE FROM {$t['testcase_keywords']} WHERE keyword_id IN " .
        "(SELECT id FROM {$t['keywords']} WHERE testproject_id = " . $pid . ")");
    $db->exec_query("DELETE FROM {$t['keywords']} WHERE testproject_id = " . $pid);
    $tp = new testproject($db);
    $tp->delete($pid, 1);
}

$projectMgr = new testproject($db);
$suiteMgr = new testsuite($db);
$caseMgr = new testcase($db);
$adminId = 1;

$item = new stdClass();
$item->name = 'TKC2099';
$item->prefix = 'TKC';
$item->notes = 'fixture for #2099 keyword coverage';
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

$planId = intval((new testplan($db))->create('TKC Plan', 'plan for #2099', $projectId));
$suiteA = intval($suiteMgr->create($projectId, 'TKC Alpha', 'first suite')['id']);
$suiteB = intval($suiteMgr->create($projectId, 'TKC Beta', 'second suite')['id']);

function tkcCase($mgr, $suiteId, $name)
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
    return array('id' => intval($ret['id']), 'tcversion_id' => intval($ret['tcversion_id']));
}

$cases = array(
    tkcCase($caseMgr, $suiteA, 'Tagged with two keywords'),
    tkcCase($caseMgr, $suiteA, 'Tagged with one keyword'),
    tkcCase($caseMgr, $suiteA, 'Untagged case'),
    tkcCase($caseMgr, $suiteB, 'Another tagged case'),
    tkcCase($caseMgr, $suiteB, 'Another untagged case'),
);

$keywordNames = array('regression', 'smoke', 'security');
$keywordIds = array();
foreach ($keywordNames as $name) {
    $db->exec_query("INSERT INTO {$t['keywords']} (keyword, testproject_id, notes) " .
        "VALUES ('" . $name . "'," . $projectId . ",'fixture keyword')");
    $rs = $db->get_recordset("SELECT id FROM {$t['keywords']} " .
        "WHERE testproject_id = " . $projectId . " AND keyword = '" . $name . "'");
    $keywordIds[$name] = intval($rs[0]['id']);
}

$links = array(
    0 => array('regression', 'smoke'),
    1 => array('smoke'),
    3 => array('security', 'regression'),
);
foreach ($links as $index => $names) {
    foreach ($names as $name) {
        $db->exec_query("INSERT INTO {$t['testcase_keywords']} " .
            "(testcase_id, tcversion_id, keyword_id) VALUES (" .
            intval($cases[$index]['id']) . "," . intval($cases[$index]['tcversion_id']) .
            "," . intval($keywordIds[$name]) . ")");
    }
}

$hash = password_hash('norights', PASSWORD_DEFAULT);
$db->exec_query("INSERT INTO users " .
    "(login,password,role_id,email,first,last,locale,default_testproject_id,active,cookie_string,auth_method) " .
    "VALUES ('tkcnorights','" . $hash . "',3,'tkc@no.local','No','Rights','en_GB',0,1," .
    "'ck_tkc_norights','DB') ON DUPLICATE KEY UPDATE password=VALUES(password)," .
    "role_id=3,active=1,auth_method='DB'");

echo "project=$projectId plan=$planId suiteA=$suiteA suiteB=$suiteB\n";
foreach ($cases as $i => $c) {
    echo "case$i=" . $c['id'] . " tcversion=" . $c['tcversion_id'] . "\n";
}
echo "keywords=" . json_encode($keywordIds) . "\n";
