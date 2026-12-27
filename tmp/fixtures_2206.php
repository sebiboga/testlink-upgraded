<?php
// Re-runnable fixture for issue #2206 (test case narrative drift).
// Run from repo root: php tmp/fixtures_2206.php
require_once('config.inc.php');
require_once('common.php');
require_once('testproject.class.php');
require_once('testsuite.class.php');
require_once('testcase.class.php');

$db = new database(DB_TYPE);
doDBConnect($db);
$t = tlObjectWithDB::getDBTables(array('nodes_hierarchy', 'testprojects', 'tcversions'));

$old = $db->get_recordset(
    "SELECT id FROM {$t['nodes_hierarchy']} WHERE name = 'NDR2206' AND node_type_id = 1");
foreach ((array)$old as $row) {
    $pid = intval($row['id']);
    $tp = new testproject($db);
    $tp->delete($pid, 1);
}

$projectMgr = new testproject($db);
$suiteMgr = new testsuite($db);
$caseMgr = new testcase($db);

$item = new stdClass();
$item->name = 'NDR2206';
$item->prefix = 'NDR';
$item->notes = 'fixture for #2206 narrative drift';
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

$rootSuite = intval($suiteMgr->create($projectId, 'NDR Root Suite', 'root')['id']);
$childSuite = intval($suiteMgr->create($rootSuite, 'NDR Child Suite', 'child')['id']);

function ndrCase($mgr, $suiteId, $name, $summary, $preconditions)
{
    $step = new stdClass();
    $step->step_number = 1;
    $step->actions = 'run ' . $name;
    $step->expected_results = 'pass';
    $step->execution_type = TESTCASE_EXECUTION_TYPE_MANUAL;
    $ret = $mgr->create($suiteId, $name, $summary, $preconditions, array($step), 1,
        '', testcase::DEFAULT_ORDER, testcase::AUTOMATIC_ID,
        TESTCASE_EXECUTION_TYPE_MANUAL, 2);
    if (!$ret['status_ok'] || $ret['id'] <= 0) {
        die("testcase create failed: $name\n");
    }
    return array('tcase_id' => intval($ret['id']), 'version_id' => intval($ret['tcversion_id']));
}

function ndrVersion($db, $t, $tcaseId, $name, $version, $summary, $preconditions)
{
    $db->exec_query("INSERT INTO {$t['nodes_hierarchy']} (name, parent_id, node_type_id) " .
        "VALUES ('" . $db->prepare_string($name) . "'," . $tcaseId . ",4)");
    $rs = $db->get_recordset("SELECT MAX(id) AS id FROM {$t['nodes_hierarchy']}");
    $vid = intval($rs[0]['id']);
    $rs0 = $db->get_recordset(
        "SELECT tv.tc_external_id FROM {$t['tcversions']} tv " .
        "JOIN {$t['nodes_hierarchy']} n ON n.id = tv.id " .
        "WHERE n.parent_id = " . intval($tcaseId) . " ORDER BY tv.version LIMIT 1");
    $ext = !empty($rs0) ? intval($rs0[0]['tc_external_id']) : 0;
    $db->exec_query("INSERT INTO {$t['tcversions']} " .
        "(id, version, layout, status, summary, preconditions, importance, author_id, " .
        "tc_external_id, creation_ts, modification_ts, active, is_open, execution_type) " .
        "VALUES (" . $vid . "," . $version . ",1,1,'" . $db->prepare_string($summary) . "','" .
        $db->prepare_string($preconditions) . "',2,1," . $ext . ",NOW(),NOW(),1,1,1)");
    return $vid;
}

// 1. lost_all: v1 had both summary+preconditions, v2 blank
$c = ndrCase($caseMgr, $rootSuite, 'NDR lost all', 'Verify login with valid credentials', 'User exists and is active');
ndrVersion($db, $t, $c['tcase_id'], 'NDR lost all', 2, '', '');

// 2. lost_some: v1 had both, v2 kept summary but lost preconditions
$c = ndrCase($caseMgr, $rootSuite, 'NDR lost some', 'Verify password reset flow', 'Account has valid email');
ndrVersion($db, $t, $c['tcase_id'], 'NDR lost some', 2, 'Verify password reset flow', '');

// 3. changed: summary rewritten keeping some words, preconditions stable
$c = ndrCase($caseMgr, $childSuite, 'NDR changed text', 'Verify checkout totals and taxes', 'Cart has items');
ndrVersion($db, $t, $c['tcase_id'], 'NDR changed text', 2, 'Verify checkout totals', 'Cart has items');

// 4. added: v1 blank narrative, v2 adds summary
$c = ndrCase($caseMgr, $childSuite, 'NDR added text', '', '');
ndrVersion($db, $t, $c['tcase_id'], 'NDR added text', 2, 'Verify invoice download', '');

// 5. stable: v1 and v2 identical
$c = ndrCase($caseMgr, $rootSuite, 'NDR stable text', 'Verify search results', 'Index is ready');
ndrVersion($db, $t, $c['tcase_id'], 'NDR stable text', 2, 'Verify search results', 'Index is ready');

// 6. single: one version only with narrative
ndrCase($caseMgr, $childSuite, 'NDR single version', 'Verify single-version summary', 'No preconditions needed');

// 7. blank: no narrative anywhere
ndrCase($caseMgr, $rootSuite, 'NDR blank narrative', '', '');

// 8. formula guard in summary
$c = ndrCase($caseMgr, $childSuite, 'NDR formula guard', '=SUM(A1) check totals', '');
ndrVersion($db, $t, $c['tcase_id'], 'NDR formula guard', 2, '=SUM(A1) check totals and tax', '');

echo "NDR2206 fixture created: project=$projectId rootSuite=$rootSuite childSuite=$childSuite\n";
