<?php
// Re-runnable fixture for issue #2097 (cross-platform divergence report).
// Run from repo root: php tmp/fixtures_2097.php
require_once('config.inc.php');
require_once('common.php');

$db = new database(DB_TYPE);
doDBConnect($db);
$t = tlObjectWithDB::getDBTables(array(
    'nodes_hierarchy', 'testprojects', 'testplans', 'builds', 'platforms',
    'testplan_platforms', 'testplan_tcversions', 'executions', 'users',
));

$old = $db->get_recordset(
    "SELECT id FROM {$t['nodes_hierarchy']} WHERE name = 'PDV2097' AND node_type_id = 1");
foreach ((array)$old as $row) {
    $pid = intval($row['id']);
    $plans = $db->get_recordset("SELECT id FROM {$t['testplans']} WHERE testproject_id = " . $pid);
    foreach ((array)$plans as $pl) {
        $tpid = intval($pl['id']);
        $db->exec_query("DELETE FROM {$t['executions']} WHERE testplan_id = " . $tpid);
        $db->exec_query("DELETE FROM {$t['testplan_tcversions']} WHERE testplan_id = " . $tpid);
        $db->exec_query("DELETE FROM {$t['testplan_platforms']} WHERE testplan_id = " . $tpid);
        $db->exec_query("DELETE FROM {$t['builds']} WHERE testproject_id = " . $pid);
    }
    $tp = new testproject($db);
    $tp->delete($pid, 1);
}

$projectMgr = new testproject($db);
$planMgr = new testplan($db);
$caseMgr = new testcase($db);
$suiteMgr = new testsuite($db);
$buildMgr = new build($db);
$platformMgr = new tlPlatform($db);
$adminId = 1;

$item = new stdClass();
$item->name = 'PDV2097';
$item->prefix = 'PDV';
$item->notes = 'fixture for #2097 cross-platform divergence';
$item->color = '';
$item->active = 1;
$item->is_public = 1;
$opts = new stdClass();
$opts->requirementsEnabled = 0;
$opts->testPriorityEnabled = 1;
$opts->automationEnabled = 0;
$opts->inventoryEnabled = 0;
$opts->platformsEnabled = 1;
$opts->testcasecfEnabled = 0;
$opts->requirementcfEnabled = 0;
$item->options = $opts;
$projectId = intval($projectMgr->create($item));
$projectMgr->setActive($projectId);

function pdvPlatform($db, $mgr, $projectId, $name)
{
    $mgr->setTestProjectID($projectId);
    $p = new stdClass();
    $p->name = $name;
    $p->notes = '';
    $p->testproject_id = $projectId;
    $p->enable_on_design = 1;
    $p->enable_on_execution = 1;
    $r = $mgr->create($p);
    if ($r['status'] != tl::OK || $r['id'] <= 0) {
        die("platform create failed: $name\n");
    }
    return intval($r['id']);
}
$pChrome = pdvPlatform($db, $platformMgr, $projectId, 'PDV-Chrome');
$pFirefox = pdvPlatform($db, $platformMgr, $projectId, 'PDV-Firefox');
$pEdge = pdvPlatform($db, $platformMgr, $projectId, 'PDV-Edge');

$planId = intval($planMgr->create('PDV Plan', 'plan for #2097', $projectId));
$suiteRet = $suiteMgr->create($projectId, 'PDV Suite', 'suite for #2097');
$suiteId = intval($suiteRet['id']);

function pdvCase($mgr, $suiteId, $name)
{
    $step = new stdClass();
    $step->step_number = 1;
    $step->actions = 'run on platform';
    $step->expected_results = 'consistent result';
    $step->execution_type = TESTCASE_EXECUTION_TYPE_MANUAL;
    $ret = $mgr->create($suiteId, $name, 'divergence fixture', '', array($step), 1,
        '', testcase::DEFAULT_ORDER, testcase::AUTOMATIC_ID,
        TESTCASE_EXECUTION_TYPE_MANUAL, 2);
    if (!$ret['status_ok'] || $ret['id'] <= 0) {
        die("testcase create failed: $name\n");
    }
    return array('id' => intval($ret['id']), 'tcversion_id' => intval($ret['tcversion_id']));
}

$names = array(
    'Pass-fail conflict', 'Pass-blocked conflict', 'Fail-blocked conflict',
    'Both pass', 'Both fail', 'Any-platform conflict', 'Single platform evidence',
);
$cases = array();
foreach ($names as $name) {
    $cases[] = pdvCase($caseMgr, $suiteId, $name);
}

$links = null;
foreach ($cases as $i => $c) {
    $links['tcversion'][$c['id']] = $c['tcversion_id'];
    if ($i === 5) {
        $links['items'][$c['id']][0] = $c['tcversion_id'];
    } elseif ($i === 6) {
        $links['items'][$c['id']][$pChrome] = $c['tcversion_id'];
    } else {
        $links['items'][$c['id']][$pChrome] = $c['tcversion_id'];
        $links['items'][$c['id']][$pFirefox] = $c['tcversion_id'];
    }
}
$planMgr->link_tcversions($planId, $links, $adminId);

// Edge is active on the plan but has no execution evidence.
$db->exec_query("INSERT INTO {$t['testplan_platforms']} (testplan_id,platform_id,active) " .
    "VALUES (" . $planId . "," . $pEdge . ",1)");

$build1 = intval($buildMgr->create($planId, 'PDV-Build-1', '', 1, 1, ''));
$build2 = intval($buildMgr->create($planId, 'PDV-Build-2', '', 1, 1, ''));

function pdvExec($db, $t, $tcv, $platform, $build, $status, $when)
{
    $db->exec_query("INSERT INTO {$t['executions']} " .
        "(status,tester_id,execution_ts,tcversion_id,tcversion_number,testplan_id,platform_id,build_id,notes) " .
        "VALUES ('" . $status . "',1,'" . $when . "'," . intval($tcv) .
        ",1," . intval($GLOBALS['pdvPlanId']) . "," . intval($platform) . "," .
        intval($build) . ",'fixture evidence')");
}
$GLOBALS['pdvPlanId'] = $planId;
$when = date('Y-m-d H:i:s', time() - 86400 * 2);

// Mixed classes.
pdvExec($db, $t, $cases[0]['tcversion_id'], $pChrome, $build1, 'p', $when);
pdvExec($db, $t, $cases[0]['tcversion_id'], $pFirefox, $build1, 'f', $when);
pdvExec($db, $t, $cases[1]['tcversion_id'], $pChrome, $build1, 'p', $when);
pdvExec($db, $t, $cases[1]['tcversion_id'], $pFirefox, $build1, 'b', $when);
pdvExec($db, $t, $cases[2]['tcversion_id'], $pChrome, $build1, 'f', $when);
pdvExec($db, $t, $cases[2]['tcversion_id'], $pFirefox, $build1, 'b', $when);
// Consistent classes.
pdvExec($db, $t, $cases[3]['tcversion_id'], $pChrome, $build1, 'p', $when);
pdvExec($db, $t, $cases[3]['tcversion_id'], $pFirefox, $build2, 'p', $when);
pdvExec($db, $t, $cases[4]['tcversion_id'], $pChrome, $build1, 'f', $when);
pdvExec($db, $t, $cases[4]['tcversion_id'], $pFirefox, $build1, 'f', $when);
// platform_id=0 assignment with conflicting evidence on two platforms.
pdvExec($db, $t, $cases[5]['tcversion_id'], $pChrome, $build1, 'p', $when);
pdvExec($db, $t, $cases[5]['tcversion_id'], $pFirefox, $build2, 'f', $when);
// Only one platform has evidence -> excluded from the report.
pdvExec($db, $t, $cases[6]['tcversion_id'], $pChrome, $build1, 'b', $when);

echo "project=$projectId plan=$planId build1=$build1 build2=$build2 " .
     "chrome=$pChrome firefox=$pFirefox edge=$pEdge\n";
echo "seeded 7 cases, 13 executions (12 included platform evidences)\n";
