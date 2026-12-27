<?php
// Re-runnable fixture for issue #2205 (test case custom field value drift).
// Run from repo root: php tmp/fixtures_2205.php
require_once('config.inc.php');
require_once('common.php');
require_once('testproject.class.php');
require_once('testsuite.class.php');
require_once('testcase.class.php');

$db = new database(DB_TYPE);
doDBConnect($db);
$t = tlObjectWithDB::getDBTables(array(
    'nodes_hierarchy', 'testprojects', 'custom_fields', 'cfield_testprojects',
    'tcversions', 'cfield_design_values',
));

$old = $db->get_recordset(
    "SELECT id FROM {$t['nodes_hierarchy']} WHERE name = 'CFD2205' AND node_type_id = 1");
foreach ((array)$old as $row) {
    $pid = intval($row['id']);
    $db->exec_query("DELETE cfv FROM {$t['cfield_design_values']} cfv " .
        "JOIN {$t['nodes_hierarchy']} n ON n.id = cfv.node_id " .
        "JOIN {$t['tcversions']} tv ON tv.id = n.id " .
        "JOIN {$t['nodes_hierarchy']} c ON c.id = n.parent_id " .
        "WHERE c.parent_id IN (SELECT id FROM {$t['nodes_hierarchy']} WHERE parent_id = " . $pid . ")");
    $db->exec_query("DELETE FROM {$t['cfield_testprojects']} WHERE testproject_id = " . $pid);
    $tp = new testproject($db);
    $tp->delete($pid, 1);
}

$projectMgr = new testproject($db);
$suiteMgr = new testsuite($db);
$caseMgr = new testcase($db);

$item = new stdClass();
$item->name = 'CFD2205';
$item->prefix = 'CFD';
$item->notes = 'fixture for #2205 custom field value drift';
$item->color = '';
$item->active = 1;
$item->is_public = 1;
$opts = new stdClass();
$opts->requirementsEnabled = 0;
$opts->testPriorityEnabled = 1;
$opts->automationEnabled = 0;
$opts->inventoryEnabled = 0;
$opts->platformsEnabled = 0;
$opts->testcasecfEnabled = 1;
$opts->requirementcfEnabled = 0;
$item->options = $opts;
$projectId = intval($projectMgr->create($item));
$projectMgr->setActive($projectId);

$rootSuite = intval($suiteMgr->create($projectId, 'CFD Root Suite', 'root')['id']);
$childSuite = intval($suiteMgr->create($rootSuite, 'CFD Child Suite', 'child')['id']);

$fieldIds = array();
$fieldSpec = array(
    array('cfd_owner', 'Owner', 'text'),
    array('cfd_component', 'Component', 'text'),
    array('cfd_risk', 'Risk Level', 'list'),
);
$order = 1;
foreach ($fieldSpec as $fs) {
    $db->exec_query("INSERT INTO {$t['custom_fields']} " .
        "(name, label, type, possible_values, default_value, valid_regexp, " .
        "length_min, length_max, show_on_design, enable_on_design, " .
        "show_on_execution, enable_on_execution, show_on_testplan_design, enable_on_testplan_design) " .
        "VALUES ('" . $fs[0] . "','" . $fs[1] . "'," . ($fs[2] === 'list' ? 4 : 0) .
        ",'" . ($fs[2] === 'list' ? 'low|medium|high' : '') . "','', '',0,0,1,1,0,0,0,0)");
    $rs = $db->get_recordset("SELECT id FROM {$t['custom_fields']} WHERE name = '" . $fs[0] . "'");
    $fid = intval($rs[0]['id']);
    $fieldIds[$fs[0]] = $fid;
    $db->exec_query("INSERT INTO {$t['cfield_testprojects']} " .
        "(field_id, testproject_id, display_order, location, active, required, " .
        "required_on_design, required_on_execution, monitorable) " .
        "VALUES (" . $fid . "," . $projectId . "," . $order . ",1,1,0,0,0,0)");
    $order++;
}

function cfdCase($mgr, $suiteId, $name)
{
    $step = new stdClass();
    $step->step_number = 1;
    $step->actions = 'run ' . $name;
    $step->expected_results = 'pass';
    $step->execution_type = TESTCASE_EXECUTION_TYPE_MANUAL;
    $ret = $mgr->create($suiteId, $name, 'summary ' . $name, '', array($step), 1,
        '', testcase::DEFAULT_ORDER, testcase::AUTOMATIC_ID,
        TESTCASE_EXECUTION_TYPE_MANUAL, 2);
    if (!$ret['status_ok'] || $ret['id'] <= 0) {
        die("testcase create failed: $name\n");
    }
    return array('tcase_id' => intval($ret['id']), 'version_id' => intval($ret['tcversion_id']));
}

function cfdAddVersion($db, $t, $tcaseId, $name, $version)
{
    $db->exec_query("INSERT INTO {$t['nodes_hierarchy']} (name, parent_id, node_type_id) " .
        "VALUES ('" . $db->prepare_string($name) . "'," . $tcaseId . ",4)");
    $rs = $db->get_recordset("SELECT MAX(id) AS id FROM {$t['nodes_hierarchy']}");
    $vid = intval($rs[0]['id']);
    $db->exec_query("INSERT INTO {$t['tcversions']} " .
        "(id, version, layout, status, summary, importance, author_id, creation_ts, " .
        "modification_ts, active, is_open, execution_type) " .
        "VALUES (" . $vid . "," . $version . ",1,1,'summary v" . $version . "',2,1,NOW(),NOW(),1,1,1)");
    return $vid;
}

function cfdSet($db, $t, $versionId, $fieldId, $value)
{
    $db->exec_query("INSERT INTO {$t['cfield_design_values']} (field_id, node_id, value) " .
        "VALUES (" . intval($fieldId) . "," . intval($versionId) . ",'" .
        $db->prepare_string($value) . "')");
}

$owner = $fieldIds['cfd_owner'];
$component = $fieldIds['cfd_component'];
$risk = $fieldIds['cfd_risk'];

// 1. lost_all: v1 had values, v2 has none
$c = cfdCase($caseMgr, $rootSuite, 'CFD lost all');
$v2 = cfdAddVersion($db, $t, $c['tcase_id'], 'CFD lost all', 2);
cfdSet($db, $t, $c['version_id'], $owner, 'Alice');
cfdSet($db, $t, $c['version_id'], $risk, 'high');

// 2. lost_some: v1 owner+component, v2 owner only
$c = cfdCase($caseMgr, $rootSuite, 'CFD lost some');
$v2 = cfdAddVersion($db, $t, $c['tcase_id'], 'CFD lost some', 2);
cfdSet($db, $t, $c['version_id'], $owner, 'Bob');
cfdSet($db, $t, $c['version_id'], $component, 'Auth');
cfdSet($db, $t, $v2, $owner, 'Bob');

// 3. changed: v1 owner=Bob, v2 owner=Carol
$c = cfdCase($caseMgr, $childSuite, 'CFD changed value');
$v2 = cfdAddVersion($db, $t, $c['tcase_id'], 'CFD changed value', 2);
cfdSet($db, $t, $c['version_id'], $owner, 'Bob');
cfdSet($db, $t, $c['version_id'], $risk, 'medium');
cfdSet($db, $t, $v2, $owner, 'Carol');
cfdSet($db, $t, $v2, $risk, 'medium');

// 4. added: v1 owner only, v2 owner + component
$c = cfdCase($caseMgr, $childSuite, 'CFD added value');
$v2 = cfdAddVersion($db, $t, $c['tcase_id'], 'CFD added value', 2);
cfdSet($db, $t, $c['version_id'], $owner, 'Dave');
cfdSet($db, $t, $v2, $owner, 'Dave');
cfdSet($db, $t, $v2, $component, 'Billing');

// 5. stable: v1 owner=Eve, v2 owner=Eve
$c = cfdCase($caseMgr, $rootSuite, 'CFD stable values');
$v2 = cfdAddVersion($db, $t, $c['tcase_id'], 'CFD stable values', 2);
cfdSet($db, $t, $c['version_id'], $owner, 'Eve');
cfdSet($db, $t, $v2, $owner, 'Eve');

// 6. single: one version with values
$c = cfdCase($caseMgr, $childSuite, 'CFD single version');
cfdSet($db, $t, $c['version_id'], $owner, 'Frank');
cfdSet($db, $t, $c['version_id'], $component, 'Search');

// 7. untagged: one version, no values
cfdCase($caseMgr, $rootSuite, 'CFD no values');

// 8. lost_some with formula-like value for CSV guard test
$c = cfdCase($caseMgr, $childSuite, 'CFD formula guard');
$v2 = cfdAddVersion($db, $t, $c['tcase_id'], 'CFD formula guard', 2);
cfdSet($db, $t, $c['version_id'], $owner, '=SUM(A1)');
cfdSet($db, $t, $c['version_id'], $component, 'Reports');
cfdSet($db, $t, $v2, $owner, '=SUM(A1)');

echo "CFD2205 fixture created: project=$projectId rootSuite=$rootSuite childSuite=$childSuite\n";
