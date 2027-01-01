<?php
/**
 * TestLink Open Source Project - http://testlink.sourceforge.net/ 
 * This script is distributed under the GNU General Public License 2 or later. 
 *
 * @filesource	reports.cfg.php
 *
 * SCOPE: Definition of report/metrics menu 
 * 
 */

/** type of documents */
define('DOC_TEST_SPEC', 'testspec');
define('DOC_TEST_PLAN_DESIGN', 'testplan');
define('DOC_TEST_PLAN_EXECUTION', 'testreport');
define('DOC_TEST_PLAN_EXECUTION_ON_BUILD', 'testreport_onbuild');
define('DOC_REQ_SPEC', 'reqspec');
define('SINGLE_TESTCASE', 'testcase');
define('SINGLE_REQ', 'requirement');
define('SINGLE_REQSPEC', 'single_reqspec');

define('FORMAT_HTML', 0);
define('FORMAT_ODT', 1);
define('FORMAT_ODS', 2);
define('FORMAT_XLS', 3);
define('FORMAT_MSWORD', 4);
define('FORMAT_PDF', 5);
define('FORMAT_MAIL_HTML', 6);

/** supported document formats (value = localization ID) */
$tlCfg->reports_formats = array( FORMAT_HTML => 'format_html',
	                               FORMAT_MSWORD => 'format_pseudo_msword',
								                 FORMAT_MAIL_HTML => 'format_mail_html');

/** Mime Content Type */
$tlCfg->reports_applications = 
  array(FORMAT_HTML => 'text/html',
  	    FORMAT_XLS => 'application/vnd.ms-excel', 
				FORMAT_MSWORD => 'application/vnd.ms-word');


/** Report file extenssion */
$tlCfg->reports_file_extension = 
  array(FORMAT_HTML => 'html',FORMAT_XLS => 'xls',FORMAT_MSWORD => 'doc');


/** 
 * @VAR $tlCfg->reports_list['report_identifier'] 
 * definition of default set of reports
 * title - title string identifier
 * url - http path (without testPlanId and format)
 * enabled - availability
 * 	1. all (everytime),
 * 	2. bts (if bug tracker is connected only), 
 * 	3. req (if project has available requirements only)
 */
$tlCfg->reports_list['test_plan'] = array(
	'title' => 'link_report_test_plan',
	'url' => 'lib/results/printDocOptions.php?type=' . DOC_TEST_PLAN_DESIGN,
	'enabled' => 'all',
	'directLink' => '%1$sgui/templates/results/reportPrint.html?type=test_plan&level=testproject&id=%3$s&tproject_id=%3$s&tplan_id=%4$s&apikey=%2$s',
	'format' => 'format_html,format_pseudo_msword'
);
$tlCfg->reports_list['test_report'] = array(
	'title' => 'link_report_test_report',
	'url' => 'lib/results/printDocOptions.php?type=' . DOC_TEST_PLAN_EXECUTION,
	'enabled' => 'all',
	'directLink' => '%1$sgui/templates/results/reportPrint.html?type=test_report&level=testproject&id=%3$s&tproject_id=%3$s&tplan_id=%4$s&apikey=%2$s',
	'format' => 'format_html,format_pseudo_msword'
);

$tlCfg->reports_list['test_report_on_build'] = array(
	'title' => 'link_report_test_report_on_build',
	'url' => 'lib/results/printDocOptions.php?type=' . DOC_TEST_PLAN_EXECUTION_ON_BUILD,
	'enabled' => 'all',
	'format' => 'format_html,format_pseudo_msword'
);

$tlCfg->reports_list['metrics_tp_general'] = array(
	'title' => 'link_report_general_tp_metrics',
	'url' => 'lib/results/resultsGeneral.php',
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&format=0&type=metrics_tp_general',
	'format' => 'format_html,format_pseudo_ods'
);

$tlCfg->reports_list['report_by_tsuite'] = 
  array('title' => 'link_report_by_tsuite',
        'url' => 'lib/results/resultsByTSuite.php',
        'enabled' => 'all',
        'directLink' => 
          '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&format=0&type=report_by_tsuite',
        'format' => 'format_html'
);

$tlCfg->reports_list['baseline_l1l2'] = 
  array('title' => 'baseline_l1l2',
        'url' => 'lib/results/baselinel1l2.php',
        'enabled' => 'all',
        'directLink' => 
          '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&format=0' .
          '&type=baseline_l1l2',
        'format' => 'format_html'
);


$tlCfg->reports_list['results_by_tester_per_build'] = array(
	'title' => 'link_report_by_tester_per_build',
	'url' => 'lib/results/resultsByTesterPerBuild.php',
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&format=0&type=results_by_tester_per_build',
	'format' => 'format_html'
);

$tlCfg->reports_list['assigned_tc_overview'] = array(
	'title' => 'link_assigned_tc_overview',
	'url' => 'lib/testcases/tcAssignedToUser.php?show_all_users=1&show_inactive_and_closed=1',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #838 - Results by Multiple Builds modernized: gui/templates/results/
// resultsMoreBuilds.html + api/reports more_builds_init/more_builds actions.
// The legacy resultsMoreBuildsGUI.php used 'url' => 'lib/results/...' with
// XLS/ODS/email formats, but its report-query (resultsMoreBuilds.php) is dead
// code, so only the HTML format is offered (served by the BFF matrix).
$tlCfg->reports_list['results_custom_query'] = array(
	'title' => 'link_report_metrics_more_builds',
	'url' => 'gui/templates/results/resultsMoreBuilds.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);
$tlCfg->reports_list['results_matrix'] = array(
	'title' => 'link_report_test',
	'url' => 'lib/results/resultsTC.php',
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&type=results_matrix',
	'format' => 'format_html,format_pseudo_ods'
);

$tlCfg->reports_list['results_flat'] = array(
	'title' => 'link_report_test_flat',
	'url' => 'lib/results/resultsTCFlat.php',
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&type=results_flat',
	'format' => 'format_html,format_mail_html'
);

/* 20191210 */
$tlCfg->reports_list['abslatest_results_matrix'] = array(
	'title' => 'link_report_test_absolute_latest_exec',
	'url' => 'lib/results/resultsTCAbsoluteLatest.php',
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&type=results_matrix',
	'format' => 'format_html,format_pseudo_ods'
);


$tlCfg->reports_list['list_tc_failed'] = array(
	'title' => 'link_report_failed',
	'url' => 'lib/results/resultsByStatus.php?type=' . $tlCfg->results['status_code']['failed'],
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&type=list_tc_failed',
	'format' => 'format_html,format_pseudo_ods'
);
$tlCfg->reports_list['list_tc_blocked'] = array(
	'title' => 'link_report_blocked_tcs',
	'url' => 'lib/results/resultsByStatus.php?type=' . $tlCfg->results['status_code']['blocked'],
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&type=list_tc_blocked',
	'format' => 'format_html,format_pseudo_ods'
);

$tlCfg->reports_list['list_tc_not_run'] = array(
	'title' => 'link_report_not_run',
	'url' => 'lib/results/resultsByStatus.php?type=' . $tlCfg->results['status_code']['not_run'],
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&type=list_tc_not_run',
	'format' => 'format_html,format_pseudo_ods',
	'misc' => array('bugs_not_linked' => false)
);

$tlCfg->reports_list['never_run'] = array(
	'title' => 'link_report_never_run',
	'url' => 'gui/templates/results/neverRun.html',
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&type=never_run',
	'format' => 'format_html,format_pseudo_ods',
	'misc' => array('bugs_not_linked' => false)
);


$tlCfg->reports_list['tcases_without_tester'] = array(
	'title' => 'link_report_tcases_without_tester',
	'url' => 'gui/templates/results/casesWithoutTester.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);
$tlCfg->reports_list['charts_basic'] = array(
	'title' => 'link_charts',
	'url' => 'lib/results/charts.php',
	'enabled' => 'all', 
	'directLink' => '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&type=charts_basic',
	'format' => 'format_html'
);
$tlCfg->reports_list['results_requirements'] = array(
	'title' => 'link_report_reqs_coverage',
	'url' => 'lib/results/resultsReqs.php',
	'enabled' => 'req',
	'directLink' => '',
	'format' => 'format_html'
);

// Refs #1065 - Requirements Traceability Matrix report (enhancement screen,
// no legacy lib/results counterpart). Backed by the api/rtm BFF, which builds
// the req <-> test-case matrix from req_coverage + executions and enforces
// testplan_metrics. Lives under the requirements-enabled ('req') gate like
// the Requirement Coverage report it complements.
$tlCfg->reports_list['requirements_traceability_matrix'] = array(
	'title' => 'link_report_requirements_traceability',
	'url' => 'gui/templates/results/rtm.html',
	'enabled' => 'req',
	'directLink' => '',
	'format' => 'format_html'
);

// Refs #1965 (roadmap #1065) - Requirement Spec Coverage Summary. The RTM
// report is requirement-centric; #1065 also asks for a coverage summary by
// module / feature / requirement group, which in TestLink is the requirement
// SPECIFICATION. This read-only view rolls the RTM coverage semantics up per
// requirement spec (api/reqspeccoverage enforces testplan_metrics).
$tlCfg->reports_list['req_spec_coverage'] = array(
	'title' => 'link_report_req_spec_coverage',
	'url' => 'gui/templates/results/reqSpecCoverage.html',
	'enabled' => 'req',
	'directLink' => '',
	'format' => 'format_html'
);


// Refs #843 - Uncovered Test Cases report modernized
// (gui/templates/results/uncoveredTestCases.html + api/reports uncovered_testcases action).
$tlCfg->reports_list['uncovered_testcases'] = array(
	'title' => 'link_report_uncovered_testcases',
	'url' => 'gui/templates/results/uncoveredTestCases.html',
	'enabled' => 'req',
	'format' => 'format_html'
);

// Refs #1277 - Risk-Based Testing (likelihood x impact + risk-coverage view),
// modernized: gui/templates/results/riskCoverage.html + api/riskcoverage.
$tlCfg->reports_list['risk_coverage'] = array(
	'title' => 'link_report_risk_coverage',
	'url' => 'gui/templates/results/riskCoverage.html',
	'enabled' => 'all',
	'directLink' => '',
	'format' => 'format_html'
);

// Refs #1067 - Release Quality Gates / Go-No-Go dashboard (enhancement screen,
// no legacy lib/results counterpart). Backed by the api/qualitygate BFF, which
// aggregates progress, pass rate, failed/blocked cases, unaddressed-failure
// evidence and requirement coverage into configurable gates + a release
// verdict, enforcing testplan_metrics on the owning project. Available for
// every plan ('all'): the requirement-coverage gate degrades to N/A when the
// project has requirements disabled.
$tlCfg->reports_list['release_quality_gates'] = array(
	'title' => 'link_report_quality_gates',
	'url' => 'gui/templates/results/qualityGate.html',
	'enabled' => 'all',
	'directLink' => '',
	'format' => 'format_html'
);

// Refs #1063: Performance Test Reports (JMeter JTL Viewer). Net-new modern
// screen: 1.9.20 shipped no JMeter/JTL viewer at all. STATELESS - the user
// uploads a JTL result log (CSV or XML) which the api/perfreports BFF parses
// on the fly (nothing persisted; the schema has no performance tables). The
// project is mandatory (testplan_metrics on the owning project), so the entry
// is available for every plan ('all') but hidden while no test project is
// selected, exactly like the quality-gates report.
$tlCfg->reports_list['performance_reports'] = array(
	'title' => 'link_report_performance_reports',
	'url' => 'gui/templates/results/perfReports.html',
	'enabled' => 'all',
	'directLink' => '',
	'format' => 'format_html'
);

// Refs #2145: JMeter JTL Viewer with saved runs. The persistent companion to
// the stateless Performance Test Reports screen above: JTL results are stored
// per test project (tc_jmeter_runs) so runs can be compared and reopened later.
$tlCfg->reports_list['jmeter_jtl_viewer'] = array(
	'title' => 'link_report_jmeter_jtl_viewer',
	'url' => 'gui/templates/results/jmeterJtlViewer.html',
	'enabled' => 'all',
	'directLink' => '',
	'format' => 'format_html'
);

// Refs #1062 / #1921: Automation Test Reports. Net-new modern screen: 1.9.20
// shipped no automation-reporting screen (automated results were written to the
// same tl executions table as manual ones, never split by execution_type).
// Backed by the api/automationreports BFF, which aggregates the plan's linked
// test-case versions by version execution_type (manual vs automated) with the
// latest execution status, a per-build trend and a failed/blocked worklist,
// enforcing testplan_metrics on the owning project. Available for every plan
// ('all'): a plan with no executions degrades to an empty report.
$tlCfg->reports_list['automation_reports'] = array(
	'title' => 'link_report_automation_reports',
	'url' => 'gui/templates/results/automationReports.html',
	'enabled' => 'all',
	'directLink' => '',
	'format' => 'format_html'
);

// Refs #1064 - CI/CD Automated Result Publishing (enhancement screen: 1.9.20
// shipped no CI/CD-facing entry point at all - automated results could only be
// imported via the TestLink-XML "Import Results" screen, never the JUnit XML
// that GitHub Actions / GitLab / Jenkins / Azure DevOps actually emit). Backed
// by the api/cicdpublish BFF, which parses a JUnit XML (or JSON) artifact,
// resolves each test back to a test case assigned to the plan (external id
// first, then name) and records one execution per test on the chosen
// build/platform, enforcing testplan_execute on the owning project (a write
// gate). Available for every plan ('all'); the connector guide cards document
// the pipeline integration.
$tlCfg->reports_list['cicd_publish'] = array(
	'title' => 'link_report_cicd_publish',
	'url' => 'gui/templates/results/cicdPublish.html',
	'enabled' => 'all',
	'directLink' => '',
	'format' => 'format_html'
);

// Refs #1068 - Defect Intelligence dashboard (enhancement screen, no legacy
// lib/results counterpart). Backed by the api/defectintelligence BFF, which
// turns the plan's execution_bugs links into analytics: unaddressed failures
// (evidence gate), defect density per top-level suite, recurring failures
// across builds and distinct defect references, enforcing testplan_metrics on
// the owning project. Available for every plan ('all').
$tlCfg->reports_list['defect_intelligence'] = array(
	'title' => 'link_report_defect_intelligence',
	'url' => 'gui/templates/results/defectIntelligence.html',
	'enabled' => 'all',
	'directLink' => '',
	'format' => 'format_html'
);

// Refs #1061 / #1925 - Test Strategy Report (enhancement screen: 1.9.20 shipped
// only a static Test Strategy reference hub, never a GENERATED project-specific
// strategy document). Backed by the api/strategyreport BFF, which assembles the
// document from the project's artifacts (scope, test types & levels,
// environments, tooling, team, related plans, computed readiness) and enforces
// testplan_metrics on the owning project. Available for every project ('all').
$tlCfg->reports_list['strategy_report'] = array(
	'title' => 'link_report_strategy_report',
	'url' => 'gui/templates/results/strategyReport.html',
	'enabled' => 'all',
	'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['list_problems'] = array(
	'title' => 'link_report_total_bugs',
	'url' => 'lib/results/resultsBugs.php?type=0',
	'enabled' => 'bts',
	'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['issues_all_exec'] = array(
	'title' => 'link_report_total_bugs_all_exec',
	'url' => 'lib/results/resultsBugs.php?type=1',
	'enabled' => 'bts',
	'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['tcases_with_cf'] = array(
	'title' => 'link_report_tcases_with_cf',
	'url' => 'gui/templates/results/tcasesWithCF.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);
$tlCfg->reports_list['tplan_with_cf'] = array(
	'title' => 'link_report_tplans_with_cf',
	'url' => 'lib/results/testPlanWithCF.php',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1994 - Test Plan Custom Fields Coverage (net-new cross-plan report).
// The single-plan view (tplan_with_cf) shows the values of ONE plan; this one
// shows whether the plan-design custom fields are being filled across every
// plan of the test project. Backed by api/tplancfcoverage, right
// testplan_metrics on the addressed project. HTML only (directLink empty).
$tlCfg->reports_list['tplan_cf_coverage'] = array(
	'title' => 'link_report_tplans_cf_coverage',
	'url' => 'gui/templates/results/tplanCfCoverage.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1995 - Test Plan Keyword Coverage (net-new per-keyword report).
// keywordBarChart only charts execution-status counts; this one shows per
// keyword the plan coverage, pass rate and the project keywords with no test
// case in the plan (gaps), plus the untagged assigned versions. Backed by
// api/keywordcoverage, right testplan_metrics on the owning project.
$tlCfg->reports_list['keyword_coverage'] = array(
	'title' => 'link_report_keyword_coverage',
	'url' => 'gui/templates/results/keywordCoverage.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['free_tcases'] = array(
'title' => 'link_report_free_testcases_on_testproject',
'url' => 'lib/results/freeTestCases.php',
'enabled' => 'all', 'directLink' => '',
'format' => 'format_html'
);

// Refs #1717 - Test Cases not run on any Platform (tcNotRunAnyPlatform)
// modernized. The legacy entry was absent from this list, which is why the
// report was unreachable from the Reports ASIDE menu even though the
// controller and the dashio/classic templates still existed. It is
// re-registered here pointing at the modern screen; the BFF action
// not_run_any_platform rebuilds the report from
// tlTestPlanMetrics::getNeverRunByPlatform() and enforces
// testplan_metrics. directLink is empty: the modern screen is HTML only.
$tlCfg->reports_list['tcNotRunAnyPlatform'] = array(
	'title' => 'link_report_not_run_on_any_platform',
	'url' => 'gui/templates/results/tcNotRunAnyPlatform.html',
	// 'all' and NOT 'testplan': the Reports ASIDE block in
	// lib/general/asideMenu.php only accepts enabled = all|req|bts, and the
	// whole block is already gated on a test plan being selected
	// ($_SESSION['testplanID'] > 0). An unknown 'testplan' value makes the
	// entry silently invisible.
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1935 - Metrics & Trends dashboard (metricsTrends) modernized. This is
// a new 2.0.1 view that no legacy entry exposed: it aggregates the current
// quality snapshot plus a per-build trend (execution status + defects) for a
// test plan. Registered here pointing at the modern HTML screen; the BFF
// action 'report' enforces testplan_metrics. directLink is empty: the modern
// screen is HTML only.
$tlCfg->reports_list['metrics_trends'] = array(
	'title' => 'link_report_metrics_trends',
	'url' => 'gui/templates/results/metricsTrends.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1954 - Flaky / Unstable Test Cases report (flakyTests). A new 2.0.1
// view that no legacy entry exposed: 1.9.20 showed only the CURRENT status of
// a test case, never the pattern of its execution history, so a test case
// that fails once in a while stayed invisible. This report classifies every
// test-case version linked to the test plan as flaky / stable / unproven /
// not run. Registered here pointing at the modern HTML screen; the BFF action
// 'report' enforces testplan_metrics. directLink is empty: the modern screen
// is HTML only.
$tlCfg->reports_list['flaky_tests'] = array(
	'title' => 'link_report_flaky_tests',
	'url' => 'gui/templates/results/flakyTests.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1957 - Test Plan Comparison report (planComparison). A new 2.0.1 view
// that no legacy entry exposed: every 1.9.20 report is scoped to ONE test
// plan, so comparing two plans meant opening two report tabs and comparing
// the numbers by eye. Registered here pointing at the modern HTML screen; the
// BFF action 'report' enforces testplan_metrics on the owning project of both
// plans. directLink is empty: the modern screen is HTML only.
$tlCfg->reports_list['plan_comparison'] = array(
	'title' => 'link_report_plan_comparison',
	'url' => 'gui/templates/results/planComparison.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1961 - Test Plan Execution History report (execHistoryReport). A new
// 2.0.1 view that no legacy entry exposed: 1.9.20 showed the execution history
// of a SINGLE test case (lib/execute/execHistory.php) but no plan-wide list,
// so "what ran, when, by whom, on which build/platform, with which defects?"
// required opening the cases one by one. Registered here pointing at the
// modern HTML screen; the BFF action 'report' enforces testplan_metrics.
// directLink is empty: the modern screen is HTML only.
$tlCfg->reports_list['exec_history'] = array(
	'title' => 'link_report_exec_history',
	'url' => 'gui/templates/results/execHistoryReport.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1962 - Test Plan Build Comparison report (buildComparison). A new
// 2.0.1 view that no legacy entry exposed: 1.9.20 shows only the CURRENT
// status of a plan, planComparison compares two PLANS and metricsTrends shows
// an aggregate per-build trend - none answers "what changed for the individual
// test cases between build A and build B?". Registered here pointing at the
// modern HTML screen; the BFF action 'report' enforces testplan_metrics.
// directLink is empty: the modern screen is HTML only.
$tlCfg->reports_list['build_comparison'] = array(
	'title' => 'link_report_build_comparison',
	'url' => 'gui/templates/results/buildComparison.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1963 - Test Plan Platform Comparison report (platformComparison). A
// new 2.0.1 view: the same plan's latest status per test case, side by side
// for two platforms of the plan (fixed / regressed / new pass / new fail /
// revived / unchanged). 1.9.20 repeats the current status once per platform
// and never diffs them; buildComparison diffs two BUILDS. Registered here
// pointing at the modern HTML screen; the BFF action 'report' enforces
// testplan_metrics. directLink is empty: the modern screen is HTML only.
$tlCfg->reports_list['platform_comparison'] = array(
	'title' => 'link_report_platform_comparison',
	'url' => 'gui/templates/results/platformComparison.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1973: Test Plan Execution Burn-down (net-new screen). 1.9.20 reports are
// point-in-time snapshots; this plots the distinct executed assignments against
// the remaining-to-run over time, optionally scoped to one build. The BFF
// action 'report' enforces testplan_metrics; directLink is empty (HTML only).
$tlCfg->reports_list['exec_burndown'] = array(
	'title' => 'link_report_exec_burndown',
	'url' => 'gui/templates/results/execBurnDown.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1975 / #1073: Test Execution Duration & Throughput report (net-new
// screen). 1.9.20 stores the actual duration of every execution
// (executions.execution_duration, minutes) but no screen reports it: the
// history of a test case shows one run at a time and every report aggregates
// STATUS only. This report aggregates the recorded durations (avg / median /
// p90 / min / max / total), the per-day throughput and the slowest versions
// over a rolling window. The BFF action 'report' enforces testplan_metrics;
// directLink is empty (HTML only).
$tlCfg->reports_list['exec_duration'] = array(
	'title' => 'link_report_exec_duration',
	'url' => 'gui/templates/results/execDuration.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1976: Test Plan Attachment Inventory (net-new screen). 1.9.20 only
// lists the attachments of ONE object at a time; nothing aggregates every file
// carried by the artifacts of a test plan (plan, linked test cases, their
// versions and steps, executions). The BFF action 'init' enforces
// testplan_metrics; directLink is empty (HTML only).
$tlCfg->reports_list['attachment_inventory'] = array(
	'title' => 'link_report_attachment_inventory',
	'url' => 'gui/templates/results/attachmentInventory.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1977: Test Plan Tester Workload report (net-new screen). 1.9.20 shows
// assignments one test case at a time; nothing aggregates them per tester for
// the whole plan (assigned/done/remaining/overdue, execution results, verdict).
// The BFF action 'report' enforces testplan_metrics; directLink is empty.
$tlCfg->reports_list['tester_workload'] = array(
	'title' => 'link_report_tester_workload',
	'url' => 'gui/templates/results/testerWorkload.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1978: per-importance execution coverage (High / Medium / Low).
$tlCfg->reports_list['priority_coverage'] = array(
	'title' => 'link_report_priority_coverage',
	'url' => 'gui/templates/results/priorityCoverage.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1979: which few test cases concentrate most of the failures.
$tlCfg->reports_list['failure_pareto'] = array(
	'title' => 'link_report_failure_pareto',
	'url' => 'gui/templates/results/failurePareto.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2161: integrity audit of a plan execution history (net-new screen).
$tlCfg->reports_list['execution_data_quality'] = array(
	'title' => 'link_report_execution_data_quality',
	'url' => 'gui/templates/results/executionDataQuality.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1980: per-build execution status breakdown of the plan.
$tlCfg->reports_list['results_by_build'] = array(
	'title' => 'link_report_results_by_build',
	'url' => 'gui/templates/results/resultsByBuild.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1981: Test Plan Blocked Tests Ageing report (net-new screen). 1.9.20
// can list the test cases whose CURRENT status is blocked (Results by
// Status) but never shows the AGEING dimension: how long each test has been
// stuck blocked, in which build/platform, with the blocking note and the
// linked defects. The BFF action 'report' enforces testplan_metrics;
// directLink is empty.
$tlCfg->reports_list['blocked_ageing'] = array(
	'title' => 'link_report_blocked_ageing',
	'url' => 'gui/templates/results/blockedAgeing.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1989: Test Plan Execution Ageing (net-new report). 1.9.20 shows the
// result of each test case but never answers "which assigned test cases have
// not been executed for a long time?" - no freshness dimension exists for a
// plan. Ages each assigned (tcversion, platform) unit from its latest
// execution, buckets it (fresh/aging/stale/dormant/never) and rolls the
// buckets up per test suite. The BFF action 'report' enforces testplan_metrics.
$tlCfg->reports_list['execution_ageing'] = array(
	'title' => 'link_report_execution_ageing',
	'url' => 'gui/templates/results/executionAgeing.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2162: Test Plan Failure Retest Lag (net-new report). 1.9.20 shows only
// the latest result; this report measures how long every failed assigned unit
// waits for a passing retest (retested lag or open-failure age), bucketed
// recent/watch/overdue, with a per-suite roll-up. BFF 'report' enforces
// testplan_metrics on the owning project.
$tlCfg->reports_list['retest_lag'] = array(
	'title' => 'link_report_retest_lag',
	'url' => 'gui/templates/results/retestLag.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2163: Test Plan First Execution Latency (net-new report). 1.9.20
// shows only a case's latest result; this report measures how long every
// assigned (tcversion, platform) unit waits for its first execution, buckets
// it (same day / within a week / within a month / over a month / never) and
// rolls the buckets up per suite. BFF 'report' enforces testplan_metrics on
// the owning project.
$tlCfg->reports_list['first_execution_latency'] = array(
	'title' => 'link_report_first_execution_latency',
	'url' => 'gui/templates/results/firstExecutionLatency.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2005: Test Plan Execution Timeline (net-new report). 1.9.20 exposes
// only one test case's execution history; this report shows the whole plan's
// daily activity, result split, testers and cumulative coverage. Backed by
// the api/executiontimeline BFF (init/report), modern screen only.
$tlCfg->reports_list['execution_timeline'] = array(
	'title' => 'link_report_execution_timeline',
	'url' => 'gui/templates/results/executionTimeline.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1983: Test Plan Completion Forecast (net-new report; 1.9.20/2.0.1
// ship progress history (execBurnDown) but no forward-looking answer to
// "will this plan finish by its milestone deadline?"). Velocity over a
// trailing window, projected completion date and per-milestone comparison.
// Backed by the api/planforecast BFF (init/report), modern screen only.
$tlCfg->reports_list['plan_forecast'] = array(
	'title' => 'link_report_plan_forecast',
	'url' => 'gui/templates/results/planForecast.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1984: Test Plan Estimated vs Actual Execution Effort (net-new report).
// TestLink stores the per-version estimate (tcversions.estimated_exec_duration)
// and the actual run duration (executions.execution_duration) but no screen
// ever compares them. Backed by the api/execeffort BFF (init/report).
$tlCfg->reports_list['exec_effort'] = array(
	'title' => 'link_report_exec_effort',
	'url' => 'gui/templates/results/execEffort.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1986: Test Plan Test Case Version Churn / Rework (net-new report).
// tcversions keeps every design revision and testplan_tcversions pins some of
// them, but no 1.9.20/2.0.1 screen reports rework or outdated pins. Backed by
// the api/versionchurn BFF (init/report).
$tlCfg->reports_list['version_churn'] = array(
	'title' => 'link_report_version_churn',
	'url' => 'gui/templates/results/versionChurn.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1987: Test Plan Build x Platform Coverage Matrix (net-new report).
// 1.9.20 reports one build (resultsByBuild), one platform (resultsByPlatform)
// or an aggregate per-build trend (metricsTrends); none cross-tabulates builds
// and platforms. Backed by the api/buildplatformmatrix BFF (init/report).
$tlCfg->reports_list['build_platform_matrix'] = array(
	'title' => 'link_report_build_platform_matrix',
	'url' => 'gui/templates/results/buildPlatformMatrix.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1993: Test Plan Suite x Build Coverage Matrix (net-new report).
// 1.9.20 reports a whole plan on one build (resultsByBuild), one suite on one
// build (resultsByTSuite) or builds x platforms (buildPlatformMatrix); none
// cross-tabulates every suite against every build. Backed by the
// api/suitebuildmatrix BFF (init/report).
$tlCfg->reports_list['suite_build_matrix'] = array(
	'title' => 'link_report_suite_build_matrix',
	'url' => 'gui/templates/results/suiteBuildMatrix.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1999: Test Plan Test Case x Build Result Matrix (net-new report).
// 1.9.20 reports a whole plan on one build, one suite on one build or a
// suite/build/platform cross-tab; none cross-tabulates every individual test
// case against every build. Backed by the api/tcbuildmatrix BFF (init/report).
$tlCfg->reports_list['tc_build_matrix'] = array(
	'title' => 'link_report_tc_build_matrix',
	'url' => 'gui/templates/results/tcBuildMatrix.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1997: Test Plan Tester x Build Execution Matrix (net-new report).
// 1.9.20 reports a whole plan on one build and one tester's workload across
// builds, but never cross-tabulates every tester against every build. Backed
// by the api/testerbuildmatrix BFF (init/report).
$tlCfg->reports_list['tester_build_matrix'] = array(
	'title' => 'link_report_tester_build_matrix',
	'url' => 'gui/templates/results/testerBuildMatrix.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2136: Test Plan Tester x Platform Execution Matrix (net-new report).
$tlCfg->reports_list['tester_platform_matrix'] = array(
	'title' => 'link_report_tester_platform_matrix',
	'url' => 'gui/templates/results/testerPlatformMatrix.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1996: Test Plan Suite x Platform Coverage Matrix (net-new report).
// 1.9.20 shows one suite on one build, one plan on one build or a build x
// platform cross-tab; the pairwise suite x platform question is still missing.
// Backed by the api/suiteplatformmatrix BFF (init/report).
$tlCfg->reports_list['suite_platform_matrix'] = array(
	'title' => 'link_report_suite_platform_matrix',
	'url' => 'gui/templates/results/suitePlatformMatrix.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1988: Test Plan Execution Frequency / re-run analysis (net-new
// report). 1.9.20 reports the latest status of each test case
// (resultsByStatus/resultsMatrix) but never how often an assigned test case
// is actually re-executed, so over-tested (re-run) and under-tested (never
// run) plans stay invisible. Backed by the api/execfrequency BFF
// (init/report).
$tlCfg->reports_list['exec_frequency'] = array(
	'title' => 'link_report_exec_frequency',
	'url' => 'gui/templates/results/execFrequency.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

$report = 'report_exec_timeline';
$tlCfg->reports_list[$report] = array(
	'title' => 'link_report_exec_timeline',
	'url' => 'lib/results/execTimelineStats.php',
	'enabled' => 'all', 
	'directLink' => 
	   '%slnl.php?apikey=%s&tproject_id=%s&tplan_id=%s&format=0' .
	   '&type=' . $report,
	'format' => 'format_html'
);





// Refs #1990: Test Plan Portfolio Summary (net-new). 1.9.20 lists plans only
// as management records (planView) and every metrics report reads ONE plan
// (Plan Comparison reads exactly two), so there is no single view of the
// execution health of every plan of a test project. Backed by the
// api/planportfolio BFF (projects/init/report); directLink is empty because
// the modern screen is HTML only.
$tlCfg->reports_list['plan_portfolio'] = array(
	'title' => 'link_report_plan_portfolio',
	'url' => 'gui/templates/results/planPortfolio.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1991 - Test Plan Build Quality Trend: chronological per-build quality
// trend (snapshot per build + delta vs the previous active build).
$tlCfg->reports_list['build_trend'] = array(
	'title' => 'link_report_build_trend',
	'url' => 'gui/templates/results/buildTrend.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2056 - Build Execution Activity: per-build execution EVENTS (result
// mix, distinct cases/testers/defects, duration, active days and idle gap).
$tlCfg->reports_list['build_activity'] = array(
	'title' => 'link_report_build_activity',
	'url' => 'gui/templates/results/buildActivity.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #1992 - Test Plan Platform Coverage Matrix: platforms in columns, the
// plan's assigned test-case versions in rows, latest result per cell.
$tlCfg->reports_list['platform_matrix'] = array(
	'title' => 'link_report_platform_matrix',
	'url' => 'gui/templates/results/platformMatrix.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);


// Refs #2007: Test Plan Unassigned Tests (net-new). The 1.9.20 assignment
// editor showed WHO owns each test but never listed the assigned versions
// with no active tester; this read-only report answers that question with
// build/platform filters, KPIs and CSV. Backed by api/unassignedtests.
$tlCfg->reports_list['unassigned_tests'] = array(
	'title' => 'link_report_unassigned_tests',
	'url' => 'gui/templates/results/unassignedTests.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2011: Test Plan Linked Defects (net-new). The 1.9.20 execution bug
// links were only visible one execution at a time; this read-only report
// groups them by defect with build/platform/result filters and CSV.
$tlCfg->reports_list['linked_defects'] = array(
	'title' => 'link_report_linked_defects',
	'url' => 'gui/templates/results/linkedDefects.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2012: Test Plan Step Coverage (net-new). 1.9.20 never answered how
// completely the design steps of a plan's assigned test cases are documented.
$tlCfg->reports_list['step_coverage'] = array(
	'title' => 'link_report_step_coverage',
	'url' => 'gui/templates/results/stepCoverage.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2018: Test Plan Defect Density (net-new). Correlates execution_bugs
// with failed runs of the plan's assigned test-case versions.
$tlCfg->reports_list['defect_density'] = array(
	'title' => 'link_report_defect_density',
	'url' => 'gui/templates/results/defectDensity.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2014: Test Plan Execution Notes Coverage (net-new). 1.9.20 stores
// execution notes but never answers which assigned cases carry evidence.
$tlCfg->reports_list['exec_notes_coverage'] = array(
	'title' => 'link_report_exec_notes_coverage',
	'url' => 'gui/templates/results/execNotesCoverage.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['keyword_usage'] = array(
	'title' => 'link_report_keyword_usage',
	'url' => 'gui/templates/results/keywordUsage.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2021: Defect Severity Distribution (net-new). Classifies the distinct
// execution_bugs references of one plan into an editable severity/status registry.
$tlCfg->reports_list['defect_severity'] = array(
	'title' => 'link_report_defect_severity',
	'url' => 'gui/templates/results/defectSeverity.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2024: Step Execution Results (net-new). Step-level pass/fail/blocked
// evidence from execution_tcsteps for the assigned versions of one plan.
$tlCfg->reports_list['step_execution_results'] = array(
	'title' => 'link_report_step_execution_results',
	'url' => 'gui/templates/results/stepExecutionResults.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2042: Step Failure Hotspots (net-new). Design steps ranked by failed
// and blocked execution evidence for the assigned versions of one plan.
$tlCfg->reports_list['step_failure_hotspots'] = array(
	'title' => 'link_report_step_failure_hotspots',
	'url' => 'gui/templates/results/stepFailureHotspots.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2044: Defect Verification Gap (net-new). Linked defects whose later
// execution evidence is missing, passing (verified) or contradictory (escaped).
$tlCfg->reports_list['defect_verification'] = array(
	'title' => 'link_report_defect_verification',
	'url' => 'gui/templates/results/defectVerification.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['defect_closure_lag'] = array(
	'title' => 'link_report_defect_closure_lag',
	'url' => 'gui/templates/results/defectClosureLag.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['execution_ownership'] = array(
	'title' => 'link_report_execution_ownership',
	'url' => 'gui/templates/results/executionOwnership.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['execution_bottleneck'] = array(
	'title' => 'link_report_execution_bottleneck',
	'url' => 'gui/templates/results/executionBottleneck.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['tpwc_gaps'] = array(
	'title' => 'link_report_tpwc_gaps',
	'url' => 'gui/templates/results/tpwcGaps.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2031: Defect Arrival Rate (net-new). First appearance of distinct
// defects referenced by one plan's executions, grouped by day.
$tlCfg->reports_list['defect_arrival_rate'] = array(
	'title' => 'link_report_defect_arrival_rate',
	'url' => 'gui/templates/results/defectArrivalRate.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2036: Execution Flakiness (net-new). Status flips across the
// executions of one test plan's assigned test-case versions.
$tlCfg->reports_list['execution_flakiness'] = array(
	'title' => 'link_report_execution_flakiness',
	'url' => 'gui/templates/results/executionFlakiness.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2139: Execution Result Streak (net-new). Consecutive same-result
// runs of each assigned test-case version in one test plan.
$tlCfg->reports_list['result_streak'] = array(
	'title' => 'link_report_result_streak',
	'url' => 'gui/templates/results/resultStreak.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2144: Test Plan Execution Heatmap (net-new). Day-of-week x hour
// distribution of the plan's executions over a trailing window.
$tlCfg->reports_list['execution_heatmap'] = array(
	'title' => 'link_report_execution_heatmap',
	'url' => 'gui/templates/results/executionHeatmap.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2149: Test Plan Suite x Tester Execution Matrix (net-new). Rows are
// test suites, columns are the plan's assigned testers (+unassigned); each
// cell shows assignment and latest-execution coverage. Backed by the
// api/suitetestermatrix BFF (init/report/detail).
$tlCfg->reports_list['suite_tester_matrix'] = array(
	'title' => 'link_report_suite_tester_matrix',
	'url' => 'gui/templates/results/suiteTesterMatrix.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2152: Test Plan Cross-Tester Result Consistency (net-new). Per
// assigned (test-case version, platform) row, each tester's latest result is
// compared: consistent_* / divergent / single_tester / never_run.
$tlCfg->reports_list['tester_consistency'] = array(
	'title' => 'link_report_tester_consistency',
	'url' => 'gui/templates/results/testerConsistency.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2156: Test Plan Never-Passed Tests (net-new). Assigned rows that never
// produced a passing execution: never_run / failed_only / blocked_only /
// mixed_no_pass.
$tlCfg->reports_list['never_passed'] = array(
	'title' => 'link_report_never_passed',
	'url' => 'gui/templates/results/neverPassed.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2047: Requirement Traceability Gaps (net-new). Open, stale and
// missing requirement-to-test-case links in one test project.
$tlCfg->reports_list['requirement_traceability_gaps'] = array(
	'title' => 'link_report_requirement_traceability_gaps',
	'url' => 'gui/templates/results/reqTraceabilityGaps.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

$tlCfg->reports_list['milestone_delivery'] = array(
	'title' => 'link_report_milestone_delivery',
	'url' => 'gui/templates/results/milestoneDelivery.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2087: Test Plan Build Release Readiness (net-new). Per-build release
// verdict from the latest execution of the plan's assigned versions.
$tlCfg->reports_list['build_release_readiness'] = array(
	'title' => 'link_report_build_release_readiness',
	'url' => 'gui/templates/results/buildReleaseReadiness.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2095: Test Plan Assignment Ageing (net-new). Classifies active tester
// assignments by age / overdue deadline / latest execution evidence.
$tlCfg->reports_list['assignment_ageing'] = array(
	'title' => 'link_report_assignment_ageing',
	'url' => 'gui/templates/results/assignmentAgeing.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2097: Test Plan Cross-Platform Result Divergence (net-new). Shows where
// the same test-case version has conflicting latest results on different
// platforms of one test plan.
$tlCfg->reports_list['platform_divergence'] = array(
	'title' => 'link_report_platform_divergence',
	'url' => 'gui/templates/results/platformDivergence.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2099: Test Case Keyword Coverage (net-new project report). Shows which
// designed test cases carry keywords and which ones are still untagged.
$tlCfg->reports_list['tc_keyword_coverage'] = array(
	'title' => 'link_report_tc_keyword_coverage',
	'url' => 'gui/templates/results/tcKeywordCoverage.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2158: Test Plan Tester Execution Throughput (net-new). Per-tester
// execution output over time for the addressed plan - first runs, re-runs,
// results and active days (distinct from assignment workload).
$tlCfg->reports_list['tester_throughput'] = array(
	'title' => 'link_report_tester_throughput',
	'url' => 'gui/templates/results/testerThroughput.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2174: Test Plan Tester Diversity (net-new). How many distinct testers
// executed every assigned test of the addressed plan.
$tlCfg->reports_list['tester_diversity'] = array(
	'title' => 'link_report_tester_diversity',
	'url' => 'gui/templates/results/testerDiversity.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2177: Test Plan Design Version Drift (net-new). Compares the pinned
// design version of every assigned test with the latest version of that case.
$tlCfg->reports_list['version_drift'] = array(
	'title' => 'link_report_version_drift',
	'url' => 'gui/templates/results/versionDrift.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2182: Test Plan Build Freshness (net-new). Build age vs last
// execution evidence of the addressed plan.
$tlCfg->reports_list['build_freshness'] = array(
	'title' => 'link_report_build_freshness',
	'url' => 'gui/templates/results/buildFreshness.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2179: Test Plan Defect Linkage Gap (net-new). Failed/blocked runs
// that carry no linked defect, grouped by test case, build and platform.
$tlCfg->reports_list['defect_linkage_gap'] = array(
	'title' => 'link_report_defect_linkage_gap',
	'url' => 'gui/templates/results/defectLinkageGap.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);
$tlCfg->reports_list['req_link_freshness'] = array(
	'title' => 'link_report_req_link_freshness',
	'url' => 'gui/templates/results/reqLinkFreshness.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2159: Test Plan Execution Result Transition Matrix (net-new). Which
// previous result leads to which next result across consecutive executions.
$tlCfg->reports_list['result_transitions'] = array(
	'title' => 'link_report_result_transitions',
	'url' => 'gui/templates/results/resultTransitions.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2160: Test Plan Execution Duration Distribution (net-new). How long
// the plan's executions actually take, bucketed by recorded minutes.
$tlCfg->reports_list['duration_distribution'] = array(
	'title' => 'link_report_duration_distribution',
	'url' => 'gui/templates/results/durationDistribution.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Refs #2191: Test Plan Assignment Churn (net-new). Tester ownership changes
// across the assigned (tcversion, platform) units of one test plan.
$tlCfg->reports_list['assignment_churn'] = array(
	'title' => 'link_report_assignment_churn',
	'url' => 'gui/templates/results/assignmentChurn.html',
	'enabled' => 'all', 'directLink' => '',
	'format' => 'format_html'
);

// Add custom configuration
clearstatcache();
$f2inc = TL_ABS_PATH . 'cfg/custom_reports.cfg.php';
if ( file_exists($f2inc) ) {
  require_once($f2inc);
}
