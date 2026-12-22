<?php
/**
 * api/resultsnav — Metrics & Reports Navigator BFF
 *
 * Modernizes lib/results/resultsNavigator.php (Refs #1568): the Test Results
 * and Metrics launcher hub. Lists every report available for a test plan
 * (title + modern screen URL + direct-link + format gate), surfaces the two
 * legacy sanity warnings (plan with no test cases / no builds) and returns the
 * format selector + accessible test plans, so the Dashio screen can replicate
 * the 1.9.20 navigator 1:1.
 *
 * Routes:
 *   GET ?action=init[&tplan_id=N][&tproject_id=M][&format=N]
 *     -> context (rights/plans/format/reportTypes) + warning flags + report
 *        items (name, href to the modern screen, directLink, format).
 *        Semantics: testplan_metrics right (legacy checkRights()), plan falls
 *        back to the session testplan, format key -1 as in legacy.
 *        401 anon / 400 no plan / 403 no right / 405 non-GET.
 * Session-based auth, JSON I/O, no Smarty.
 */
require_once(__DIR__ . '/../../config.inc.php');
require_once('common.php');
require_once('users.inc.php');
require_once(__DIR__ . '/../../lib/functions/reports.class.php');

doSessionStart();

require_once(__DIR__ . '/../_guard.php');
bffSameOriginGuard();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$db = new database(DB_TYPE);
doDBConnect($db);

$userId = $_SESSION['userID'] ?? null;
if (!$userId || $userId <= 0) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Not authenticated']);
    exit;
}

$user = tlUser::getByID($db, $userId);
if (is_null($user)) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'User not found']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

$bff = function ($action) use ($db, $user) {
    $query = $_GET;

    $tproject_id = isset($query['tproject_id']) ? intval($query['tproject_id']) : 0;
    if ($tproject_id <= 0) {
        $tproject_id = isset($_SESSION['testprojectID']) ? intval($_SESSION['testprojectID']) : 0;
    }
    $tplan_id = isset($query['tplan_id']) ? intval($query['tplan_id']) : 0;
    if ($tplan_id <= 0) {
        $tplan_id = isset($_SESSION['testplanID']) ? intval($_SESSION['testplanID']) : 0;
    }

    // legacy checkRights()
    $hasRight = $user->hasRightOnProj($db, 'testplan_metrics');
    if (!$hasRight) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Missing rights: testplan_metrics'];
    }
    if ($tplan_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No active test plan in context'];
    }

    // resolve owning project (context project may be per-frame stale)
    $tables = tlObjectWithDB::getDBTables(array('testplans', 'testprojects'));
    $owning = $db->fetchOneValue(
        "SELECT tp.testproject_id FROM {$tables['testplans']} tp WHERE tp.id = " . intval($tplan_id));
    if (!$owning) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Unknown test plan'];
    }
    $tproject_id = intval($owning);

    $reports_mgr = new tlReports($db, $tplan_id);

    // report format select (legacy defaults to first reports_formats key)
    $reports_formats = config_get('reports_formats');
    $format = isset($query['format']) ? intval($query['format']) : null;
    if (!array_key_exists($format, $reports_formats)) {
        $format = count($reports_formats) ? key($reports_formats) : null;
    }

    // warnings parity (legacy initializeGui / resultsNavigator.php)
    $do_report = ['status_ok' => 1, 'msg' => ''];
    if ($reports_mgr->get_count_testcase4testplan() == 0) {
        $do_report = ['status_ok' => 0, 'msg' => lang_get('report_tplan_has_no_tcases')];
    } elseif ($reports_mgr->get_count_builds() == 0) {
        $do_report = ['status_ok' => 0, 'msg' => lang_get('report_tplan_has_no_build')];
    }

    if ($action === 'init') {
        // accessible test plans (legacy getAccessibleTestPlans combo, active only)
        $tplans = array();
        $activeAttr = 1;
        $rows = $user->getAccessibleTestPlans($db, $tproject_id, null,
                                              array('output' => 'combo', 'active' => $activeAttr));
        if (is_array($rows)) {
            $tplans = $rows;
        }

        // req/bts gating flags (legacy resultsNavigator.php computes them
        // unconditionally, safe to hoist out of the status_ok branch)
        $tprojMgr = new testproject($db);
        $tprojOpts = $tprojMgr->getOptions($tproject_id);
        $optReqs = (!empty($tprojOpts) && isset($tprojOpts->requirementsEnabled))
            ? $tprojOpts->requirementsEnabled : false;
        $btsEnabled = $tprojMgr->isIssueTrackerEnabled($tproject_id);

        if ($do_report['status_ok']) {
            $tplan_mgr = new testplan($db);
            $dmy = $tplan_mgr->get_by_id($tplan_id);
            $context = new stdClass();
            $context->tproject_id = $tproject_id;
            $context->tplan_id = $tplan_id;
            $context->apikey = is_array($dmy) ? $dmy['api_key'] : '';
            $context->imgSet = array(
                'link_to_report' => '<i class="fa fa-link" aria-hidden="true"></i>',
            );

            $items = $reports_mgr->get_list_reports($context, $btsEnabled, $optReqs,
                                                    $reports_formats[$format]);
        } else {
            $items = array();
        }

        // map legacy report URLs onto their modern Dashio screens
        $legacy2modern = array(
            'test_plan' => 'gui/templates/results/reportPrint.html',
            'test_report' => 'gui/templates/results/reportPrint.html',
            'test_report_on_build' => 'gui/templates/results/reportPrint.html',
            'metrics_tp_general' => 'gui/templates/results/metricsDashboard.html',
            'report_by_tsuite' => 'gui/templates/results/resultsByTSuite.html',
            'baseline_l1l2' => 'gui/templates/results/baselineL1L2.html',
            'results_by_tester_per_build' => 'gui/templates/results/resultsByTesterPerBuild.html',
            'assigned_tc_overview' => 'gui/templates/results/tcAssignedToUser.html',
            'results_custom_query' => 'gui/templates/results/resultsMoreBuilds.html',
            'results_matrix' => 'gui/templates/results/resultsMatrix.html',
            'results_flat' => 'gui/templates/results/resultsTCFlat.html',
            'abslatest_results_matrix' => 'gui/templates/results/absoluteLatest.html',
            'list_tc_failed' => 'gui/templates/results/resultsByStatus.html',
            'list_tc_blocked' => 'gui/templates/results/resultsByStatus.html',
            'list_tc_not_run' => 'gui/templates/results/resultsByStatus.html',
            'never_run' => 'gui/templates/results/neverRun.html',
            'tcases_without_tester' => 'gui/templates/results/casesWithoutTester.html',
            'charts_basic' => 'gui/templates/results/charts.html',
            'results_requirements' => 'gui/templates/results/resultsRequirements.html',
            'requirements_traceability_matrix' => 'gui/templates/results/rtm.html',
            'uncovered_testcases' => 'gui/templates/results/uncoveredTestCases.html',
            'risk_coverage' => 'gui/templates/results/riskCoverage.html',
            'list_problems' => 'gui/templates/results/resultsBugs.html',
            'issues_all_exec' => 'gui/templates/results/resultsBugs.html',
            'tcases_with_cf' => 'gui/templates/results/tcasesWithCF.html',
            'tplan_with_cf' => 'gui/templates/results/tplanWithCF.html',
            'tplan_cf_coverage' => 'gui/templates/results/tplanCfCoverage.html',
            // Refs #1995: Test Plan Keyword Coverage report.
            'keyword_coverage' => 'gui/templates/results/keywordCoverage.html',
            'free_tcases' => 'gui/templates/results/freeTestCases.html',
            'report_exec_timeline' => 'gui/templates/results/execTimelineStats.html',
            // Refs #1954: Flaky / Unstable Test Cases report.
            'flaky_tests' => 'gui/templates/results/flakyTests.html',
            // Refs #1957: Test Plan Comparison report.
            'plan_comparison' => 'gui/templates/results/planComparison.html',
            // Refs #1963: Test Plan Platform Comparison report.
            'platform_comparison' => 'gui/templates/results/platformComparison.html',
            // Refs #1973: Test Plan Execution Burn-down report.
            'exec_burndown' => 'gui/templates/results/execBurnDown.html',
            // Refs #1975 / #1073: Test Execution Duration & Throughput report.
            'exec_duration' => 'gui/templates/results/execDuration.html',
            // Refs #1977: Test Plan Tester Workload report.
            'tester_workload' => 'gui/templates/results/testerWorkload.html',
            // Refs #1979: Test Plan Failure Pareto report.
            'failure_pareto' => 'gui/templates/results/failurePareto.html',
            // Refs #2161: Test Plan Execution Data Quality report.
            'execution_data_quality' => 'gui/templates/results/executionDataQuality.html',
            // Refs #1980: Test Plan Results by Build report.
            'results_by_build' => 'gui/templates/results/resultsByBuild.html',
            // Refs #1981: Test Plan Blocked Tests Ageing report.
            'blocked_ageing' => 'gui/templates/results/blockedAgeing.html',
            // Refs #1989: Test Plan Execution Ageing report.
            'execution_ageing' => 'gui/templates/results/executionAgeing.html',
            // Refs #2162: Test Plan Failure Retest Lag report.
            'retest_lag' => 'gui/templates/results/retestLag.html',
            // Refs #2163: Test Plan First Execution Latency report.
            'first_execution_latency' => 'gui/templates/results/firstExecutionLatency.html',
            // Refs #2005: Test Plan Execution Timeline report.
            'execution_timeline' => 'gui/templates/results/executionTimeline.html',
            // Refs #2007: Test Plan Unassigned Tests report.
            'unassigned_tests' => 'gui/templates/results/unassignedTests.html',
            // Refs #1986: Test Plan Test Case Version Churn report.
            'version_churn' => 'gui/templates/results/versionChurn.html',
            // Refs #1988: Test Plan Execution Frequency / re-run analysis.
            'exec_frequency' => 'gui/templates/results/execFrequency.html',
            // Refs #1990: Test Plan Portfolio Summary (cross-plan health).
            'plan_portfolio' => 'gui/templates/results/planPortfolio.html',
            // Refs #1991: Test Plan Build Quality Trend (chronological).
            'build_trend' => 'gui/templates/results/buildTrend.html',
            // Refs #2056: Test Plan Build Execution Activity (per-build events).
            'build_activity' => 'gui/templates/results/buildActivity.html',
            // Refs #1992: Test Plan Platform Coverage Matrix.
            'platform_matrix' => 'gui/templates/results/platformMatrix.html',
            // Refs #2018: Test Plan Defect Density.
            'defect_density' => 'gui/templates/results/defectDensity.html',
            // Refs #2021: Test Plan Defect Severity Distribution.
            'defect_severity' => 'gui/templates/results/defectSeverity.html',
            // Refs #2024: Test Plan Step Execution Results.
            'step_execution_results' => 'gui/templates/results/stepExecutionResults.html',
            'step_failure_hotspots' => 'gui/templates/results/stepFailureHotspots.html',
            'defect_verification' => 'gui/templates/results/defectVerification.html',
            'defect_closure_lag' => 'gui/templates/results/defectClosureLag.html',
            'execution_ownership' => 'gui/templates/results/executionOwnership.html',
            // Refs #2136: Test Plan Tester x Platform Execution Matrix.
            'tester_platform_matrix' => 'gui/templates/results/testerPlatformMatrix.html',
            'execution_bottleneck' => 'gui/templates/results/executionBottleneck.html',

            // Refs #2047: Requirement Traceability Gaps.
            'requirement_traceability_gaps' => 'gui/templates/results/reqTraceabilityGaps.html',
            // Refs #2031: Test Plan Defect Arrival Rate.
            'defect_arrival_rate' => 'gui/templates/results/defectArrivalRate.html',
            // Refs #2036: Test Plan Execution Flakiness.
            'execution_flakiness' => 'gui/templates/results/executionFlakiness.html',
            // Refs #2139: Test Plan Execution Result Streak.
            'result_streak' => 'gui/templates/results/resultStreak.html',
            // Refs #2144: Test Plan Execution Heatmap.
            'execution_heatmap' => 'gui/templates/results/executionHeatmap.html',
            // Refs #2149: Test Plan Suite x Tester Execution Matrix.
            'suite_tester_matrix' => 'gui/templates/results/suiteTesterMatrix.html',
            // Refs #2152: Test Plan Cross-Tester Result Consistency.
            'tester_consistency' => 'gui/templates/results/testerConsistency.html',
            // Refs #2156: Test Plan Never-Passed Tests.
            'never_passed' => 'gui/templates/results/neverPassed.html',
            // Refs #2158: Test Plan Tester Execution Throughput.
            'tester_throughput' => 'gui/templates/results/testerThroughput.html',
            // Refs #2174: Test Plan Tester Diversity.
            'tester_diversity' => 'gui/templates/results/testerDiversity.html',
            'version_drift' => 'gui/templates/results/versionDrift.html',
            // Refs #2182: Test Plan Build Freshness.
            'build_freshness' => 'gui/templates/results/buildFreshness.html',
            // Refs #2179: Test Plan Defect Linkage Gap.
            'defect_linkage_gap' => 'gui/templates/results/defectLinkageGap.html',
            'req_link_freshness' => 'gui/templates/results/reqLinkFreshness.html',
            // Refs #2159: Test Plan Execution Result Transition Matrix.
            'result_transitions' => 'gui/templates/results/resultTransitions.html',
            // Refs #2160: Test Plan Execution Duration Distribution.
            'duration_distribution' => 'gui/templates/results/durationDistribution.html',
            // Refs #2191: Test Plan Assignment Churn.
            'assignment_churn' => 'gui/templates/results/assignmentChurn.html',
        );

        $reportList = config_get('reports_list');
        $ctx = "tplan_id={$tplan_id}&tproject_id={$tproject_id}";
        $formatKey = $reports_formats[$format];
        $list = array();
        $n = 0;
        foreach ($reportList as $key => &$rptItem) {
            // replicate get_list_reports()'s enabled + format gating so that
            // key <-> item pairing stays aligned when req/bts reports are skipped
            $isEnabled = ($rptItem['enabled'] == 'all')
                || (($rptItem['enabled'] == 'req') && $optReqs)
                || (($rptItem['enabled'] == 'bts') && $btsEnabled);
            if (!$isEnabled) {
                continue;
            }
            if (strpos(',' . $rptItem['format'], $formatKey) <= 0) {
                continue;
            }
            if (!isset($items[$n])) {
                $n++;
                continue;
            }
            $href = $items[$n]['href'];
            if (isset($legacy2modern[$key])
                && (strpos($href, 'lib/') === 0 || strpos($href, 'gui/templates') === 0)) {
                // the explicit map always wins: the legacy controllers and the
                // modern screens that replace them (e.g. resultsMoreBuilds)
                $href = '/' . $legacy2modern[$key] . '?' . $ctx;
            } elseif (strpos(ltrim($href, '/'), 'gui/templates') === 0) {
                // Refs #1955: a modernized report that is NOT listed in
                // $legacy2modern keeps the relative cfg url ('gui/templates/...'),
                // and the browser resolves it against this launcher page
                // (/gui/templates/results/) -> /gui/templates/results/gui/templates/...
                // -> 404. Root it and attach the shared context query.
                $href = '/' . ltrim($href, '/');
                $href = rtrim($href, '?&');
                $href .= (strpos($href, '?') === false ? '?' : '&') . $ctx;
            } elseif (strpos($href, 'http') !== 0 && strpos($href, '/') !== 0) {
                // any other relative url (a custom report added by the
                // administrator): root it too, the launcher page would resolve
                // it against /gui/templates/results/ and answer 404
                $href = '/' . ltrim($href, '/');
                $href = rtrim($href, '?&');
                $href .= (strpos($href, '?') === false ? '?' : '&') . $ctx;
            }
            $entry = array(
                'key' => $key,
                'name' => $items[$n]['name'],
                'format' => isset($rptItem['format']) ? $rptItem['format'] : '',
                'href' => $href,
                'directLink' => isset($items[$n]['directLink']) ? $items[$n]['directLink'] : '',
            );
            $list[] = $entry;
            $n++;
        }

        $reportTypes = array();
        foreach ($reports_formats as $k => $v) {
            $reportTypes[$k] = lang_get($v);
        }

        return array(
            'status' => 'ok',
            'context' => array(
                'tproject_id' => $tproject_id,
                'tplan_id' => $tplan_id,
                'format' => $format,
                'hasRight' => true,
                'tplans' => $tplans,
                'reportTypes' => $reportTypes,
                'warning' => $do_report['status_ok'] ? null : $do_report['msg'],
            ),
            'reports' => $list,
        );
    }

    http_response_code(400);
    return array('status' => 'error', 'message' => 'Unknown action');
};

try {
    $action = isset($_GET['action']) ? $_GET['action'] : '';
    $needle = 'init';
    if (substr($action, 0, strlen($needle)) === $needle) {
        echo json_encode($bff('init'));
    } else {
        http_response_code(400);
        echo json_encode(array('status' => 'error', 'message' => 'Unknown or missing action'));
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('status' => 'error', 'message' => 'Server error'));
}