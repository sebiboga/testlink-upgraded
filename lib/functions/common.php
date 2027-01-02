<?php
/**
 * TestLink Open Source Project - http://testlink.sourceforge.net/
 * This script is distributed under the GNU General Public License 2 or later.
 * 
 * Load core functions for TestLink GUI
 * Common functions: database connection, session and data initialization,
 * maintain $_SESSION data, redirect page, log, etc.
 * 
 * Note: this file must uses only globally used functionality and cannot include 
 * a feature specific code because of performance and readability reasons
 *
 * @filesource  common.php
 * @package     TestLink
 * @author      TestLink community
 * @Copyright   2005,2022 TestLink community 
 * @link        http://www.testlink.org
 *
 */

/** core and parenthal classes */
require_once('object.class.php');
require_once('metastring.class.php');

/** PHP 8.1+ compatibility shims */
require_once('php81_compat.php');

/** Testlink Plugin API helper methods, must be included before lang_api.php */
require_once('plugin_api.php');

/** library for localization */
require_once('lang_api.php');

/** logging functions */
require_once('logging.inc.php');
require_once('logger.class.php');
require_once('pagestatistics.class.php');

/** library of database wrapper */
require_once('database.class.php');

/** user right checking */
require_once('roles.inc.php');

/** Testlink Smarty class wrapper sets up the default smarty settings for testlink */
require_once('tlsmarty.inc.php');

/** Initialize the Event System */
require_once('event_api.php' );

// Needed to avoid problems with Smarty 3
spl_autoload_register('tlAutoload');

/** CSRF security functions. */
/** TL_APICALL => TICKET 0007190 */
if( !defined('TL_APICALL') )
{
  require_once("csrf.php");
}  

/** Input data validation */
require_once("inputparameter.inc.php");

/** @TODO use the next include only if it is used -> must be removed */
// require_once("testproject.class.php"); 
require_once("treeMenu.inc.php");


// 20130526 checks need to be done in order to understand if this class is really needed
require_once("exec_cfield_mgr.class.php");   

/**
 * Automatic loader for PHP classes
 * See PHP Manual for details 
 */
function tlAutoload($class_name)  {

  // exceptions
  // 1. remove prefix and convert lower case
  $tlClasses = null;
  $tlClassPrefixLen = 2;
  $classFileName = $class_name;

   
  // 2. add a lower case directory 
  $addDirToInclude = [];

  // this way Zend_Loader_Autoloader will take care of these classes.
  // Needed in order to make work bugzillaxmlrpc interface
  if( strstr($class_name,'Zend_') !== FALSE ) {
    return false;
  }

  // Workaround
  // https://github.com/smarty-php/smarty/issues/344 
  // https://github.com/smarty-php/smarty/pull/345
  if( strpos($class_name,'Smarty_Internal_Compile_') !== FALSE ) {
    return false;
  }

  if (isset($tlClasses[$classFileName])) {
    $len = tlStringLen($classFileName) - $tlClassPrefixLen;
    $classFileName = strtolower(tlSubstr($classFileName,$tlClassPrefixLen,$len));
  }
  
  if (isset($addDirToInclude[$class_name])) {
    $classFileName = strtolower($class_name) . "/" . $class_name;
  }  

  // Plugin special processing, class name ends with Plugin (see plugin_register())
  // Does not use autoload
  if( preg_match('/Plugin$/', $class_name) == 1 ) {
    return;
  }  


  // fix provided by BitNami for:
  // Reason: We had a problem integrating TestLink with other apps. 
  // You can reproduce it installing ThinkUp and TestLink applications in the same stack. 

  $classFile = $classFileName . '.class.php';

  // Issue #1593: resolve before including. include_once() on a file that is not
  // shipped does NOT throw, it raises TWO E_WARNINGs ("Failed to open stream" +
  // "Failed opening ... for inclusion"), so the catch(Exception) below never saw
  // them and watchPHPErrors() wrote both into `events` on every request touching
  // a missing class - and shutdownLogger() commits them even on a fatal. Live
  // instance: contoursoapInterface (reqmgrsystems.type=1), never ported here.
  // Look the file up first, with the search order include() itself uses:
  // include_path, then the current working directory.
  $resolvedClassFile = stream_resolve_include_path($classFile);
  if( $resolvedClassFile === false && is_file($classFile) ) {
    $resolvedClassFile = $classFile;
  }
  if( $resolvedClassFile === false || !is_file($resolvedClassFile) ) {
    // Not a real file: stay undefined and let PHP raise its usual
    // "Class not found" Error at the `new` / class_exists() site, so nothing is
    // logged as a PHP warning. Guarded callers keep degrading gracefully
    // (tlReqMgrSystem::checkConnection, #1625); an UNGUARDED instantiation
    // still fatals - tlReqMgrSystem::getInterfaceObject(), tracked as #1629.
    return;
  }

  try {
      include_once $resolvedClassFile;
  } 
  catch (Exception $e) {
  }  
  
}


// ----- End of loading and begin functions ---------------------------------------------

/** @var integer global main DB connection identifier */
$db = 0;


/**
 * Redirect the browser to the modern generic Info / Notice page - Refs #1899.
 *
 * Modernizes workAreaSimple.tpl (the last standalone feedback renderer without
 * a twin). Legacy title/content was rendered inline by three producers:
 *   - doDBConnect(..., true)  -> fatal DB connection failure (code db_connect_fail)
 *   - displayInfo()           -> report document error  (code missing_testplan)
 *   - firstLogin.php          -> self-signup disabled    (code signup_disabled)
 * The modern page (gui/templates/feedback/info.html + api/info/index.php) is a
 * static file + DB-free BFF, so it renders even when the database is down.
 *
 * The target is a PATH-ONLY Location (no scheme/host read from client headers),
 * so it is same-origin by construction - no open-redirect surface. The install
 * root is derived from TL_ABS_PATH under DOCUMENT_ROOT (falling back to the
 * session basehref path, then the running script's directory), so the link is
 * correct whether the caller lives at the root or under /lib/results/.
 *
 * @param string $code  stable machine id (db_connect_fail|missing_testplan|
 *                      signup_disabled|generic)
 */
function redirectToInfoPage($code) {
  if (!is_string($code) || $code === '') {
    $code = 'generic';
  }

  // Resolve the install-root path. null => "could not derive, fall back below";
  // '' => install root IS the document root (correct, do NOT fall through).
  $base = null;
  if (isset($_SESSION['basehref']) && is_string($_SESSION['basehref'])
      && $_SESSION['basehref'] !== '') {
    $bp = parse_url($_SESSION['basehref']);
    if (is_array($bp) && isset($bp['path'])) {
      $base = rtrim($bp['path'], '/');
    }
  }
  if ($base === null && defined('TL_ABS_PATH') && isset($_SERVER['DOCUMENT_ROOT'])) {
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT']);
    $tlRoot  = realpath(TL_ABS_PATH);
    if ($docRoot !== false && $tlRoot !== false &&
        strpos($tlRoot, $docRoot) === 0) {
      $base = rtrim(str_replace('\\', '/', substr($tlRoot, strlen($docRoot))), '/');
    }
  }
  if ($base === null) {
    $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
  }

  $target = $base . '/gui/templates/feedback/info.html?code=' . rawurlencode($code);

  if (!headers_sent()) {
    header('Location: ' . $target, true, 302);
  } else {
    echo "<script type='text/javascript'>window.location.replace("
       . json_encode($target, JSON_HEX_TAG | JSON_HEX_AMP) . ");</script>";
  }
  exit();
}


/**
 * Redirect to the modernized "No access to feature" page - Refs #1902.
 *
 * Modernizes gui/templates/dashio/feedback/noaccesstofeature.tpl, the last
 * standalone full-page feedback renderer in feedback/ without a modern twin.
 * In 1.9.20 the right-check failure path (tlUser::checkGUISecurityClearance())
 * either rendered this page or silently bounced the user home with no
 * explanation; it now lands on an explanatory Dashio page (no session / no DB
 * needed) that names the requested feature.
 *
 * Same PATH-ONLY Location construction as redirectToInfoPage() - no
 * scheme/host is read from client headers, so the target is same-origin by
 * construction (no open-redirect surface).
 *
 * @param string $feature stable machine id (matches /^[a-z0-9_]{1,64}$/)
 * @param string $script  legacy script name for display (optional)
 */
function redirectToNoAccess($feature, $script = '') {
  $feature = (is_string($feature) && preg_match('/^[a-z0-9_]{1,64}$/', $feature))
    ? $feature : 'no_right';

  // Resolve the install-root path. null => "could not derive, fall back below";
  // '' => install root IS the document root (correct, do NOT fall through).
  $base = null;
  if (isset($_SESSION['basehref']) && is_string($_SESSION['basehref'])
      && $_SESSION['basehref'] !== '') {
    $bp = parse_url($_SESSION['basehref']);
    if (is_array($bp) && isset($bp['path'])) {
      $base = rtrim($bp['path'], '/');
    }
  }
  if ($base === null && defined('TL_ABS_PATH') && isset($_SERVER['DOCUMENT_ROOT'])) {
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT']);
    $tlRoot  = realpath(TL_ABS_PATH);
    if ($docRoot !== false && $tlRoot !== false &&
        strpos($tlRoot, $docRoot) === 0) {
      $base = rtrim(str_replace('\\', '/', substr($tlRoot, strlen($docRoot))), '/');
    }
  }
  if ($base === null) {
    $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
  }

  $query = array('feature' => $feature);
  if (is_string($script) && $script !== '') {
    $query['script'] = substr($script, 0, 128);
  }
  $target = $base . '/gui/templates/feedback/noAccess.html?' . http_build_query($query);

  if (!headers_sent()) {
    header('Location: ' . $target, true, 302);
  } else {
    echo "<script type='text/javascript'>window.location.replace("
       . json_encode($target, JSON_HEX_TAG | JSON_HEX_AMP) . ");</script>";
  }
  exit();
}


/**
 * Redirect to the modernized "Report sent by e-mail" confirmation screen.
 *
 * Refs #1901: replaces the legacy full-page Smarty render of
 * gui/templates/dashio/feedback/emailSent.tpl (lib/results/displayMgr.php,
 * default branch of displayReport() for FORMAT_MAIL_HTML). The send already
 * happened inside generateHtmlEmail(); this only carries the outcome to the
 * modern screen gui/templates/results/reportMailSent.html + its BFF.
 *
 * Same PATH-ONLY Location construction as redirectToInfoPage() - no
 * scheme/host is read from client headers, so the target is same-origin by
 * construction (no open-redirect surface).
 *
 * @param bool   $statusOk  result of email_send()
 * @param string $subject   report subject (legacy $mailCfg->subject)
 * @param string $to        recipient (legacy $mailCfg->to)
 * @param string $details   mailer feedback / error detail (legacy $op->msg)
 */
function redirectToReportMailSent($statusOk, $subject, $to, $details) {
  $base = null;
  if (isset($_SESSION['basehref']) && is_string($_SESSION['basehref'])
      && $_SESSION['basehref'] !== '') {
    $bp = parse_url($_SESSION['basehref']);
    if (is_array($bp) && isset($bp['path'])) {
      $base = rtrim($bp['path'], '/');
    }
  }
  if ($base === null && defined('TL_ABS_PATH') && isset($_SERVER['DOCUMENT_ROOT'])) {
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT']);
    $tlRoot  = realpath(TL_ABS_PATH);
    if ($docRoot !== false && $tlRoot !== false &&
        strpos($tlRoot, $docRoot) === 0) {
      $base = rtrim(str_replace('\\', '/', substr($tlRoot, strlen($docRoot))), '/');
    }
  }
  if ($base === null) {
    $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
  }

  $query = http_build_query(array(
    'status' => $statusOk ? 'ok' : 'ko',
    'title'  => (string)$subject,
    'to'     => (string)$to,
    'msg'    => trim((string)$details),
  ));
  $target = $base . '/gui/templates/results/reportMailSent.html?' . $query;

  if (!headers_sent()) {
    header('Location: ' . $target, true, 302);
  } else {
    echo "<script type='text/javascript'>window.location.replace("
       . json_encode($target, JSON_HEX_TAG | JSON_HEX_AMP) . ");</script>";
  }
  exit();
}


/**
 * TestLink connects to the database
 *
 * @param &$db reference to resource, here resource pointer will be returned.
 * @param $onErrorExit default false, true standard page will be displayed
 *
 * @return array
 *         aa['status'] = 1 -> OK , 0 -> KO
 *         aa['dbms_msg''] = 'ok', or $db->error_msg().
 */
function doDBConnect(&$db,$onErrorExit=false) {
  global $g_tlLogger;
  
  $charSet = config_get('charset');
  $result = array('status' => 1, 'dbms_msg' => 'ok');

  switch(DB_TYPE) {
    case 'mssql':
      $dbDriverName = 'mssqlnative';    
    break;

    default:
      $dbDriverName = DB_TYPE;
    break;  
  }

  $db = new database($dbDriverName);
  $result = $db->connect(DSN, DB_HOST, DB_USER, DB_PASS, DB_NAME);

  if (!$result['status']) {
    $result['status'] = 0;
    $search = array('<b>','</b>','<br>');
    $replace = array('',''," :: ");
    $logtext = ' Connect to database <b>' . DB_NAME . '</b> on Host <b>' . DB_HOST . '</b> fails <br>';
    $logtext .= 'DBMS Error Message: ' . $result['dbms_msg'];
    
    $logmsg  = $logtext . ($onErrorExit ? '<br>Redirection to connection fail screen.' : '');
    tLog(str_replace($search,$replace,$logmsg), 'ERROR');
    if( $onErrorExit ) {
      // MODERNIZED (Refs #1899): the legacy workAreaSimple.tpl render embedded
      // the raw DBMS error text un-escaped. Redirect to the standalone Dashio
      // Info page instead; it needs no database, so it renders during an outage.
      redirectToInfoPage('db_connect_fail');
    }
  }
  else {
    if((DB_TYPE == 'mysql') && ($charSet == 'UTF-8')) {
      $db->exec_query("SET CHARACTER SET utf8");
      $db->exec_query("SET collation_connection = 'utf8_general_ci'");
    }
  }
  
  // if we establish a DB connection, we reopen the session, 
  // to attach the db connection
  $g_tlLogger->endTransaction();
  $g_tlLogger->startTransaction();
  
  return $result;
}


/**
 * Set session data related to the current test plan
 * and saves a cookie with current testplan id
 * 
 * @param array $tplan_info result of DB query
 */
function setSessionTestPlan($tplan_info) {
  if ($tplan_info) {
    $_SESSION['testplanID'] = $tplan_info['id'];
    $_SESSION['testplanName'] = $tplan_info['name'];

    // Save testplan id for next session
    $ckObj = new stdClass();

    $ckCfg = config_get('cookie');
    $ckObj->name = $ckCfg->prefix . 'TL_lastTestPlanForUserID_' . 
                   intval($_SESSION['userID']);
    $ckObj->value = $tplan_info['id'];

    tlSetCookie($ckObj);

    tLog("Test Plan was adjusted to '" . $tplan_info['name'] . "' ID(" . $tplan_info['id'] . ')', 'INFO');
  }
  else {
    unset($_SESSION['testplanID']);
    unset($_SESSION['testplanName']);
  }
}


/**
 * Set home URL path
 * @internal revisions
 */
function setPaths()
{
  // A stored base href that still contains a script name is corrupted: it was
  // built from a request the web server routed through index.php. Left in the
  // session it compounds on every navigation and breaks all asset URLs.
  if (isset($_SESSION['basehref']) &&
      strpos($_SESSION['basehref'],'.php/') !== false)
  {
    unset($_SESSION['basehref']);
  }

  if (!isset($_SESSION['basehref']))
  {
    $_SESSION['basehref'] = get_home_url(array('force_https' => config_get('force_https')));
  }
}


/** 
 * Verify if user is log in. Redirect to login page if not.
 * 
 * @param integer $db DB identifier 
 * @param boolean $redirect if true (default) redirects user to login page, otherwise returns true/false as login status
 **/
function checkSessionValid(&$db, $redirect=true)
{
  $isValidSession = false;
  if (isset($_SESSION['userID']) && $_SESSION['userID'] > 0) {
    $now = time();
    if (($now - $_SESSION['lastActivity']) <= (config_get("sessionInactivityTimeout") * 60)) {
      $_SESSION['lastActivity'] = $now;
      $user = new tlUser($_SESSION['userID']);
      $user->readFromDB($db);
      $_SESSION['currentUser'] = $user;
      $isValidSession = true;
    }
  }

  if (!$isValidSession && $redirect) {
    tLog('Invalid session from ' . $_SERVER["REMOTE_ADDR"] . '. Redirected to login page.', 'INFO');
    
    $fName = "login.php";
    $baseDir = dirname($_SERVER['SCRIPT_FILENAME']);
        
    while(!file_exists($baseDir . DIRECTORY_SEPARATOR . $fName))
    {
      $fName = "../" . $fName;
    }
    $destination = "&destination=" . urlencode($_SERVER['REQUEST_URI']);
    redirect($fName . "?note=expired" . $destination,"top.location");
    exit();
  }
  return $isValidSession;
}


/**
 * Start session
 */
function doSessionStart($setPaths=false) {

  if( PHP_SESSION_NONE == session_status() ) {
    // Harden the session cookie: HttpOnly (no JS access) + SameSite=Lax
    // (blocks cross-site POST riding the cookie), secure auto on HTTPS.
    $secure = !empty($_SERVER['HTTPS']) &&
              strcasecmp((string)$_SERVER['HTTPS'], 'off') !== 0;
    if( PHP_VERSION_ID >= 70300 ) {
      session_set_cookie_params(array(
        'lifetime' => 99999,
        'path' => '/',
        'secure' => (bool)$secure,
        'httponly' => true,
        'samesite' => 'Lax',
      ));
    } else {
      // PHP < 7.3 has no array API / samesite support
      session_set_cookie_params(99999, '/', '', (bool)$secure, true);
    }
  }
  
  // Refs #616: guard with the session STATUS, never isset($_SESSION). After
  // `$_SESSION = null` (setUpEnvFor* clearSession) the superglobal reads as
  // unset while the session is still PHP_SESSION_ACTIVE, so isset() would
  // re-invoke session_start() and log an "Ignoring session_start() because a
  // session is already active" E_NOTICE/E_WARNING into the events table on
  // every remote/plan-link generation.
  if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
  }
  
  if($setPaths) {
    unset($_SESSION['basehref']);
    setPaths();
  }
}


/**
 * Initialize structure of top menu for the user and the project.
 * 
 * @param integer $db DB connection identifier
 * @uses $_SESSION Requires initialized project, test plan and user data.
 * @since 1.9
 *
 * @internal revisions
 */
function initTopMenu(&$db)
{
  $_SESSION['testprojectTopMenu'] = '';
  $guiTopMenu = config_get('guiTopMenu');

  $imageSet = TLSmarty::getImageSet();

  // check if Project is available
  if (isset($_SESSION['testprojectID']) && $_SESSION['testprojectID'] > 0)
  {
    $tprojMgr = new testproject($db);
    $tprojOpts = $tprojMgr->getOptions($_SESSION['testprojectID']);
    $idx = 1; 
    foreach ($guiTopMenu as $element)
    {
      // check if Test Plan is available
      $testPlanID = (isset($_SESSION['testplanID']) && $_SESSION['testplanID'] > 0) ? $_SESSION['testplanID'] : null;
      if ((!isset($element['condition'])) || ($element['condition'] == '') ||
        (($element['condition'] == 'TestPlanAvailable') && 
         !is_null($testPlanID)) ||
        (($element['condition'] == 'ReqMgmtEnabled') && 
          !empty($tprojOpts) && isset($tprojOpts->requirementsEnabled) && 
            $tprojOpts->requirementsEnabled))
      {
        // (is_null($element['right']) => no right needed => display always

        $addItem = is_null($element['right']);
        if(!$addItem)
        {
          if( is_array($element['right']))
          {
            foreach($element['right'] as $rg)
            {
              if( $addItem = (has_rights($db,$rg, $_SESSION['testprojectID'], $testPlanID) == "yes") )
              {
                break;
              }   
            }  
          } 
          else
          {
            $addItem = (has_rights($db,$element['right'], $_SESSION['testprojectID'], $testPlanID) == "yes");
          } 
        } 

        if( $addItem )
        {
          $_SESSION['testprojectTopMenu'] .= "<a href='{$element['url']}' " .
          "target='{$element['target']}' accesskey='{$element['shortcut']}' " .
          "tabindex='" . $idx++ . "'>";

          if( isset($element['imgKey']) )
          {
           // imageSet entries hold FontAwesome markup (<i class="fa ...">),
           // not image paths - emit as element content, never into src=""
           // (Refs #423).
           $_SESSION['testprojectTopMenu'] .= '<span title="' . lang_get($element['label']) . '">' .
             $imageSet[$element['imgKey']] . '</span>';
          }
          else
          {
           $_SESSION['testprojectTopMenu'] .= 
             lang_get($element['label']); 
          }  

          $_SESSION['testprojectTopMenu'] .= "</a>&nbsp;&nbsp;&nbsp;";
        }
      }
    }
    $_SESSION['testprojectTopMenu'] .= "&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;";
  }
}


/**
 * Update Project and Test Plan data on Project change or startup
 * Data are stored in $_SESSION array
 * 
 * If we receive TestPlan ID in the _SESSION then do some checks and if everything OK
 * Update this value at Session Level, to set it available in other pieces of the application
 * 
 * @param integer $db DB connection identifier
 * @param array $hash_user_sel input data for the page ($_REQUEST)
 * 
 * @uses initMenu() 
 * @internal revisions
 **/
function initProject(&$db,$hash_user_sel) {

  $ckObj = new stdClass();
  $ckCfg = config_get('cookie');

  $tproject = new testproject($db);
  $user_sel = array("tplan_id" => 0, "tproject_id" => 0 );
  $user_sel["tproject_id"] = isset($hash_user_sel['testproject']) ? intval($hash_user_sel['testproject']) : 0;
  // Also check for tproject_id parameter (used in URL navigation)
  if($user_sel["tproject_id"] == 0 && isset($hash_user_sel['tproject_id'])) {
    $user_sel["tproject_id"] = intval($hash_user_sel['tproject_id']);
  }
  $user_sel["tplan_id"] = isset($hash_user_sel['testplan']) ? intval($hash_user_sel['testplan']) : 0;
  if($user_sel["tplan_id"] == 0 && isset($hash_user_sel['tplan_id'])) {
    $user_sel["tplan_id"] = intval($hash_user_sel['tplan_id']);
  }

  $tproject_id = isset($_SESSION['testprojectID']) ? $_SESSION['testprojectID'] : 0;

  // test project is Test Plan container, then we start checking the container
  if( $user_sel["tproject_id"] != 0 ) {
    $tproject_id = $user_sel["tproject_id"];
  }
  
  // We need to do checks before updating the SESSION to cover the case that not defined but exists
  if (!$tproject_id) {
    $all_tprojects = $tproject->get_all();
    if ($all_tprojects) {
      $tproject_data = $all_tprojects[0];
      $tproject_id = $tproject_data['id'];
    }
  }
  $_SESSION['testprojectID'] = $tproject_id;

  // set a Test Plan
  // Refresh test project id after call to setSessionProject
  $tproject_id = isset($_SESSION['testprojectID']) ? $_SESSION['testprojectID'] : 0;
  $tplan_id = isset($_SESSION['testplanID']) ? $_SESSION['testplanID'] : null;

  // Now we need to validate the TestPlan
  $ckObj->name = $ckCfg->prefix .  "TL_user{$_SESSION['userID']}_proj{$tproject_id}_testPlanId";

  if($user_sel["tplan_id"] != 0) {
    $tplan_id = $user_sel["tplan_id"];
    $ckObj->value = $user_sel["tplan_id"];
    $ckObj->expire = time()+60*60*24*90;
    tlSetCookie($ckObj);
  }
  elseif (isset($_COOKIE[$ckObj->name])) {
    $tplan_id = intval($_COOKIE[$ckObj->name]);
  }
  
  // check if the specific combination of testprojectid and testplanid is valid
  $tplan_data = $_SESSION['currentUser']->getAccessibleTestPlans($db,$tproject_id,$tplan_id);
  if(is_null($tplan_data))
  {
    // Need to get first accessible test plan for user, if any exists.
    $tplan_data = $_SESSION['currentUser']->getAccessibleTestPlans($db,$tproject_id);
  }
  
  if(!is_null($tplan_data) && is_array($tplan_data) && count($tplan_data) > 0)
  {
    // reset(), NOT [0]: tlUser::getAccessibleTestPlans() returns a LIST only
    // when it runs its array_values() normalization, and that normalization is
    // guarded by 'globalRoleID != TL_ROLES_ADMIN' - for an admin the id-keyed
    // map (output=mapfull) is returned untouched, so [0] raised
    // "Undefined array key 0" and then set a NULL session test plan.
    $tplan_data = reset($tplan_data);
    setSessionTestPlan($tplan_data);
  }
  
  // initialize structure of top menu for the user and the project
  initTopMenu($db);   
}


/**
 * General GUI page initialization procedure
 * - init session
 * - init database
 * - check rights
 * - initialize project data (if requested)
 * 
 * @param integer $db DB connection identifier
 * @param boolean $initProject (optional) Set true if adjustment of Test Project or  
 *                      Test Plan is required; default is FALSE
 * @param boolean $dontCheckSession (optional) Set to true if no session should be started
 * @param string $userRightsCheckFunction (optional) name of function used to check user right needed
 *                           to execute the page
 */
function testlinkInitPage(&$db, $initProject = FALSE, 
                          $dontCheckSession = false,
                          $userRightsCheckFunction = null, 
                          $onFailureGoToLogin = false)
{
  static $pageStatistics = null;

  doSessionStart();
  setPaths();
  if( isset($_SESSION['locale']) 
      && !is_null($_SESSION['locale']) ) {
    setDateTimeFormats($_SESSION['locale']);
  } 
  doDBConnect($db);
  
  if (!$pageStatistics && (config_get('log_level') == 'EXTENDED')) {
    $pageStatistics = new tlPageStatistics($db);
  }
  
  if (!$dontCheckSession) {
    checkSessionValid($db);
  }
  
  if ($userRightsCheckFunction !== null) {
    checkUserRightsFor($db,$userRightsCheckFunction,
                       $onFailureGoToLogin);
  }
   
  // Init plugins
  plugin_init_installed();
   
  // adjust Product and Test Plan to $_SESSION
  if ($initProject) {
    initProject($db,$_REQUEST);
  }
   
  // used to disable the attachment feature if there are problems with repository path
  /** @TODO this check should not be done anytime but on login and using */
  global $g_repositoryPath;
  global $g_repositoryType;
  global $tlCfg;
  $tlCfg->attachments->disabled_msg = "";
  if($g_repositoryType == TL_REPOSITORY_TYPE_FS) {
    $ret = checkForRepositoryDir($g_repositoryPath);
    if(!$ret['status_ok']) {
      $tlCfg->attachments->enabled = FALSE;
      $tlCfg->attachments->disabled_msg = $ret['msg'];
    }
  }
}


/**
 * Redirect page to another one
 *
 * @param   string   URL of required page
 * @param   string   Browser location - use for redirection or refresh of another frame
 *                   Default: 'location'
 */
function redirect($url, $level = 'location')
{
  // XSS Attack - 06486: Cross-Site Scripting on login page
  $safeUrl = addslashes($url);
  echo "<html><head></head><body>";
  echo "<script type='text/javascript'>";
  echo "$level.href='$safeUrl';";
  echo "</script></body></html>";
  
  exit;
}


/**
 * Security parser for input strings
 * 
 * @param string $parameter
 * @return string cleaned parameter
 */
function strings_stripSlashes($parameter,$bGPC = true)
{
  if ($bGPC && !ini_get('magic_quotes_gpc'))
  { 
    return $parameter;
  }

  if (is_array($parameter))
  {
    $retParameter = null;
    if (sizeof($parameter))
    {
      foreach($parameter as $key=>$value)
      {
        if (is_array($value))
        {  
          $retParameter[$key] = strings_stripSlashes($value,$bGPC);
        }
        else
        {  
          $retParameter[$key] = stripslashes($value);
        }  
      }
    }
    return $retParameter;
  }
  else
  {  
    return stripslashes($parameter);
  }  
}


function to_boolean($alt_boolean)
{
  $the_val = 1;

  if (is_numeric($alt_boolean) && !intval($alt_boolean))
  {
    $the_val = 0;
  }
  else
  {
    $a_bool = array ("on" => 1, "y" => 1, "off" => 0, "n" => 0);
    $alt_boolean = strtolower($alt_boolean);
    if(isset($a_bool[$alt_boolean]))
    {
      $the_val = $a_bool[$alt_boolean];
    }
  }

  return $the_val;
}


/**
 * Validate string by relular expression
 *
 * @param string $str2check
 * @param string $regexp_forbidden_chars Regular expression (perl format)
 *
 * @return boolean 1: check ok, 0:check KO
 * 
 * @todo havlatm: remove as obsolete or move to inputparam.inc.php
 */
function check_string($str2check, $regexp_forbidden_chars)
{
  $status_ok = 1;

  if( $regexp_forbidden_chars != '' && !is_null($regexp_forbidden_chars))
  {
    if (preg_match($regexp_forbidden_chars, $str2check))
    {
      $status_ok=0;
    }
  }
  return $status_ok;
}


/**
 * Load global configuration to function
 * 
 * @param string $config_id key for identification of configuration parameter
 * @return mixed the configuration parameter(s)
 * 
 * @internal Revisions
 */
function config_get($config_id, $default=null) {
  $t_value = (null == $default) ? '' : $default;  
  $t_found = false;  
  $logInfo = array('msg' => "config option not available: {$config_id}", 'level' => 'WARNING');
  if(!$t_found) {
    $my = "g_" . $config_id;
    if( ($t_found = isset($GLOBALS[$my])) )
    {
      $t_value = $GLOBALS[$my];
    }
    else
    {
      $cfg = $GLOBALS['tlCfg'];
      if( ($t_found = property_exists($cfg,$config_id)) )
      {
        $t_value = $cfg->$config_id;
      }
    }
    
    if( $t_found )
    {
      $logInfo['msg'] = "config option: {$config_id} is " . 
                ((is_object($t_value) || is_array($t_value)) ? serialize($t_value) : $t_value);
      $logInfo['level'] = 'INFO';
    }
  }
  
  tLog($logInfo['msg'],$logInfo['level']);
  return $t_value;
}


/**  
 * @return boolean Return true if the parameter is an empty string or a string
 * containing only whitespace, false otherwise
 * @author Copyright (C) 2000 - 2004  Mantis Team, Kenzaburo Ito
 */ 
function is_blank( $p_var ) 
{
  $p_var = trim( $p_var );
  $str_len = strlen( $p_var );
  if ( 0 == $str_len ) {
    return true;
  }
  return false;
}


/**
 * Builds the header needed to make the content available for downloading
 *
 * @param string $content the content which should be downloaded
 * @param string $fileName the filename
 **/
function downloadContentsToFile($content,$fileName,$opt=null)
{
  $my = array();
  $my['opt'] = array('Content-Type' => 'text/plain');
  $my['opt'] = array_merge($my['opt'], (array)$opt);
  $charSet = config_get('charset');

  ob_get_clean();
  header('Pragma: public' );
  header('Content-Type: ' . $my['opt']['Content-Type'] . "; charset={$charSet}; name={$fileName}" );
  header('Content-Transfer-Encoding: BASE64;' );
  header('Content-Disposition: attachment; filename="' . $fileName .'"');
  echo $content;
}


/**
 * helper function for performance timing
 * 
 * @TODO havlatm: Andreas, move to logger?
 * returns: ?
 */
function microtime_float()
{
   list($usec, $sec) = explode(" ", microtime());
   return ((float)$usec + (float)$sec);
}


/**
 * Converts a priority weight (urgency * importance) to HIGH, MEDUIM or LOW
 *
 * @return integer HIGH, MEDUIM or LOW
 */
function priority_to_level($priority) {
  $urgencyImportance = config_get('urgencyImportance');
  
  if ($priority >= $urgencyImportance->threshold['high']) {
    return HIGH;
  } else if ($priority < $urgencyImportance->threshold['low']) {
    return LOW;
  } else {
    return MEDIUM;
  }
}


/**
 * Get the named php ini variable but return it as a bool
 * 
 * @author Copyright (C) 2000 - 2004  Mantis Team, Kenzaburo Ito
 */
function ini_get_bool( $p_name ) {
  $result = ini_get( $p_name );

  if ( is_string( $result ) ) {
    switch ( $result ) {
      case 'off':
      case 'false':
      case 'no':
      case 'none':
      case '':
      case '0':
        return false;
        break;
      case 'on':
      case 'true':
      case 'yes':
      case '1':
        return true;
        break;
    }
  } else {
    return (bool)$result;
  }
}


/**
 * Trim string and limit to N chars
 * 
 * @param string
 * @param int [len]: how many chars return
 *
 * @return string trimmed string
 *
 * @author Francisco Mancardi - 20050905 - refactoring
 */
function trim_and_limit($s, $len = 100)
{
  $s = trim($s);
  if (tlStringLen($s) > $len) {
    $s = tlSubStr($s, 0, $len);
  }

  return $s;
}


/** @todo havlatm - 20100207 - what's that? and why here. Remove' */
// nodes_order format:  NODE_ID-?,NODE_ID-?
// 2-0,10-0,3-0
function transform_nodes_order($nodes_order,$node_to_exclude=null)
{
  $fa = explode(',',$nodes_order);

  foreach($fa as $key => $value)
  {
  // $value= X-Y
  $fb = explode('-',$value);

  if( is_null($node_to_exclude) || $fb[0] != $node_to_exclude)
  {
     $nodes_id[]=$fb[0];
  }
  }

  return $nodes_id;
}


/**
 * Checks $_FILES for errors while uploading
 * 
 * @param array $fInfo an array used by uploading files ($_FILES)
 * @return string containing an error message (if any)
 */
function getFileUploadErrorMessage($fInfo,$tlInfo=null)
{
  $msg = null;
  if (isset($fInfo['error'])) {
    switch($fInfo['error']) {
      case UPLOAD_ERR_INI_SIZE:
        $msg = lang_get('error_file_size_larger_than_maximum_size_check_php_ini');
      break;
      
      case UPLOAD_ERR_FORM_SIZE:
        $msg = lang_get('error_file_size_larger_than_maximum_size');
      break;
      
      case UPLOAD_ERR_PARTIAL:
      case UPLOAD_ERR_NO_FILE:
        $msg = lang_get('error_file_upload');
      break;
    }
  }

  if (null == $msg && null != $tlInfo && $tlInfo->statusOK == false) {
    $msg = lang_get('FILE_UPLOAD_' . $tlInfo->statusCode);
    if( property_exists($tlInfo,'msg') ) {
      $msg = $tlInfo->msg;
    }
  }
  return $msg;
}


/**
 * Redirect to a page with static html defined in locale/en_GB/texts.php
 * 
 * @param string $key keyword for finding exact html text in definition array
 */
function show_instructions($key, $refreshTree=0)
{
    $myURL = $_SESSION['basehref'] . "gui/templates/documentation/staticPage.html?key={$key}";
    
    if( $refreshTree )
    {
        $myURL .= "&refreshTree=1";  
    }
    redirect($myURL);
}


/**
 * @TODO: franciscom - 20091003 - document return value
 */
function templateConfiguration($template2get=null)
{
  $custom_templates = config_get('tpl');
  $access_key = $template2get;
  if( is_null($access_key) )
  {
    $access_key = str_replace('.php','',basename($_SERVER['SCRIPT_NAME']));
  }
  
  $path_parts=explode("/",dirname($_SERVER['SCRIPT_NAME']));
  $last_part=array_pop($path_parts);
  $tcfg = new stdClass();
  $tcfg->template_dir = "{$last_part}/";
  $tcfg->default_template = isset($custom_templates[$access_key]) ? $custom_templates[$access_key] : ($access_key . '.tpl');
  $tcfg->template = null;
  $tcfg->tpl = $tcfg->template_dir . $tcfg->default_template;
  return $tcfg;
}


/**
 * Check if an string is a valid ISO date/time
 *          accepted format: YYYY-MM-DD HH:MM:SS
 * 
 * @param string $ISODateTime datetime to check
 * @return boolean True if string has correct format
 * 
 * @internal   
 * rev: 20080907 - franciscom - Code taked form PHP manual
 */
function isValidISODateTime($ISODateTime)
{
   $dateParts=array('YEAR' => 1, 'MONTH' => 2 , 'DAY' => 3);
   
   $matches=null;
   $status_ok=false;
   if (preg_match("/^(\d{4})-(\d{2})-(\d{2}) ([01][0-9]|2[0-3]):([0-5][0-9]):([0-5][0-9])$/", $ISODateTime, $matches)) 
   {
       $status_ok=checkdate($matches[$dateParts['MONTH']],$matches[$dateParts['DAY']],$matches[$dateParts['YEAR']]);
   }
   return $status_ok;
}

/**
 * Check if a localized timestamp is valid
 * uses split_localized_date()
 *
 */
function is_valid_date($timestamp, $dateFormat) {
  $date_array = split_localized_date($timestamp,$dateFormat);
  
  $status_ok = false;
  if ($date_array != null) {
    $status_ok = checkdate($date_array['month'],$date_array['day'],$date_array['year']);
  }
  
  return $status_ok;
}

/**
 * Returns array containing date pieces for a given timestamp according to dateFormat
 */

function split_localized_date($timestamp,$dateFormat) 
{
  if(strlen(trim($timestamp)) == 0)
  {
    return null;
  }
  
  $splitChar = null;
  $needle = array(".","-","/","%");
  foreach($needle as $target)
  {
    if (strpos($timestamp,$target) !== false) 
    {
      $splitChar = $target;
      break;
    }
  }
  // Refs #1889: no delimiter found -> the value is not a parseable localized date.
  // Previously $splitChar stayed null and explode(null,...) below threw a PHP 8
  // ValueError (fatal, HTTP 500 / 0 bytes). Return null: callers already treat a
  // null result as "invalid date" (empty timestamp returns null just above).
  if ($splitChar === null) 
  {
    return null;
  }
  // put each char of strippedDateFormat into an Array Element
  $strippedDateFormat = str_replace($needle,"",$dateFormat);
  $format = preg_split('//', $strippedDateFormat, -1, PREG_SPLIT_NO_EMPTY);
  $pieces = explode($splitChar,$timestamp);
  $result = array();
  if( count($pieces) == 3 )  // MAGIC ALLOWED 
  {
    $k2t = array('Y' => 'year', 'm' => 'month', 'd' => 'day');
    foreach ($format as $idx => $access) 
    {
      $result[$k2t[$access]] = $pieces[$idx];
    }
  }
  return $result;
}


/**
 * 
 *
 */
function checkUserRightsFor(&$db,$pfn,$onFailureGoToLogin=false)
{
  $script = basename($_SERVER['PHP_SELF']);
  $currentUser = $_SESSION['currentUser'];
  $doExit = false;
  $action = null;

  $m2call = $pfn;
  $arguments = null;
  if( is_object($pfn) )
  {
    $m2call = $pfn->method;
    $arguments = $pfn->args;
  }
  
  
  if (!$m2call($db,$currentUser,$arguments,$action)) {
    if (!$action) {
      $action = "any";
    }
    logAuditEvent(TLS("audit_security_user_right_missing",$currentUser->login,$script,$action),
                  $action,$currentUser->dbID,"users");
    $doExit = true;
  }
  
  if($doExit)
  {   
    $myURL = $_SESSION['basehref'];
    if($onFailureGoToLogin)
    {
      unset($_SESSION['currentUser']);
      redirect($myURL ."login.php");
    }
    else
    {   
      redirect($myURL,"top.location");
    }
    exit();
  }
}


function tlStringLen($str)
{
  $charset = config_get('charset'); 
  $nLen = iconv_strlen($str,$charset);
  if ($nLen === false)
  {
    throw new Exception("Invalid UTF-8 Data detected!");
  }
  return $nLen; 
}


function tlSubStr($str,$start,$length = null)
{
  $charset = config_get('charset');
  if ($length === null)
  {
    $length = iconv_strlen($str,$charset);
  } 
  // BUGID 3951: replaced iconv_substr() by mb_substr()
  $function_call = "mb_substr";
  if (function_exists('iconv_substr') && version_compare(PHP_VERSION, '5.2.0') >= 0) {
    $function_call = "iconv_substr";
  }
  return $function_call($str,$start,$length,$charset);
}

/**
 * Get text from a configured item template for editor objects
 * 
 * @param $itemTemplate identifies a TestLink item that can have
 *        templates that can be loaded when creating an item to semplify
 *        or guide user's work.
 *        $itemTemplate is a property (of type stdClass) of $tlCfg configuration object.
 *
 *        supported values:
 *        testcase_template
 *
 * @param $webEditorName webeditor name, that identifies a propety of $tlCfg->$itemTemplate
 *        that holds input tenmplate configuration
 * 
 * @param $defaultText text to use if:
 *        $tlCfg->itemTemplate OR $tlCfg->itemTemplate->$webEditorName 
 *        does not exists.
 *
 */
function getItemTemplateContents($itemTemplate, $webEditorName, $defaultText='') {
    $editorTemplate = config_get($itemTemplate);
    $value=$defaultText;
    if( !is_null($editorTemplate) ) {
      if (property_exists($editorTemplate, $webEditorName)) {
        switch($editorTemplate->$webEditorName->type) {
          case 'string':
            $value = $editorTemplate->$webEditorName->value;
          break;
             
          case 'string_id':
            $value = lang_get($editorTemplate->$webEditorName->value);
          break;
             
          case 'file':
            $value = getFileContents($editorTemplate->$webEditorName->value);
            if (is_null($value)) {
              $value = lang_get('problems_trying_to_access_template') . 
                       " {$editorTemplate->$webEditorName->value} ";
            } 
          break;
             
          case 'none':
          default:
          break;
        }
      }
    }
    return $value; 
}


/**
 * Builds a string $testCasePrefix . $glueChar . $external_id
 *
 * @param string $testCasePrefix prefix for the project without glue character
 * @param mixed $external_id
 */
function buildExternalIdString($testCasePrefix, $external_id)
{
  static $glueChar;
  if (!$glueChar) {
    $glueChar = config_get('testcase_cfg')->glue_character;
  }
  return $testCasePrefix . $glueChar . $external_id;

}

/**
 * 
 *
 */
function displayMemUsage($msg='')
{
  $dx = date('l jS \of F Y h:i:s A');
  echo "<br>{$msg} :: <b>{$dx}</b> <br>";       
  ob_flush();flush();
  echo "memory:" . memory_get_usage() . " - PEAK -> " . memory_get_peak_usage() .'<br>';
  ob_flush();flush();
}

/**
 *
 */
function setUpEnvForRemoteAccess(&$dbHandler,$apikey,$rightsCheck=null,$opt=null)
{
  $my = array('opt' => array('setPaths' => false,'clearSession' => false));
  $my['opt'] = array_merge($my['opt'],(array)$opt);

  if($my['opt']['clearSession'])
  {
    $_SESSION = null;
  }

  doSessionStart($my['opt']['setPaths']);
  if( isset($_SESSION['locale']) && !is_null($_SESSION['locale']) )
  {
    setDateTimeFormats($_SESSION['locale']);
  } 
  doDBConnect($dbHandler);

  $user = tlUser::getByAPIKey($dbHandler,$apikey);
  if( count($user) == 1 ) {
    $_SESSION['lastActivity'] = time();
    $userObj = new tlUser(key($user));
    $userObj->readFromDB($dbHandler);
    $_SESSION['currentUser'] = $userObj;
    $_SESSION['userID'] = $userObj->dbID;
    $_SESSION['locale'] = $userObj->locale;

    // if user do this:
    // 1. login to test link
    // 2. get direct link and open in new tab or new window while still logged 
    // 3. logout
    // If user refresh tab / window open on (2), because on (3) we destroyed
    // session we have loose basehref, and we are not able to recreate it.
    // Without basehref we are not able to get CSS, JS, etc.
    // In this situation we destroy session, this way user is forced to login
    // again in one of two ways
    // a. using the direct link
    // b. using traditional login
    // In both way we assure that behaivour will be OK.
    //
    if (!isset($_SESSION['basehref'])) {
      session_unset();
      session_destroy();
      if(property_exists($rightsCheck, 'redirect_target') 
         && !is_null($rightsCheck->redirect_target)) {
        redirect($rightsCheck->redirect_target);  
      } else {
        // best guess for all features that live on ./lib/results/
        redirect("../../login.php?note=logout");  
      } 
        
      exit();
    }  
 

    if(!is_null($rightsCheck)) {
      checkUserRightsFor($dbHandler,$rightsCheck,true);
    }
  }
}



/*
  returns map with config values and strings translated (using lang_get()) 
  to be used on user interface  for a Test link configuration option that 
  is structure in this way:
    config_option = array( string_value => any_value, ...)

    All this works if TL_ strings defined on strings.txt follows this naming standard.  

    For a config option like:
    $tlCfg->workflowStatus=array('draft' => 1, 'review' => 2);
 

    will exists:  $TL_workflowStatus_draft='...';
                  $TL_workflowStatus_review='...';

    @param string configKey: valus used on call to standard test link
                             method to get configuration option

    @param string accessMode: two values allowed 'key', 'code'
                              indicates how the returned map must be indexed.

                              'key' => will be indexed by string                          
                                       value that is key of config option

                              'code' => will be indexed by value of config option         

  @example

   $tlCfg->workflowStatus=array('draft' => 1, 'review' => 2);
   $i18nlabels = getLabels('workflowStatus','key');
   array_keys($i18nlabels) will return array('draft','review');
 

   $tlCfg->workflowStatus=array('draft' => 1, 'review' => 2);
   $i18nlabels = getLabels('workflowStatus','code');
   array_keys($i18nlabels) will return array(1,2);

   @internal revisions
   @since 1.9.7
*/

function getConfigAndLabels($configKey,$accessMode='key')
{
  $stringKeyCode = config_get($configKey);
  $labels=null;
  foreach( $stringKeyCode as $accessKey => $code )
  {
    $index = ($accessMode == 'key') ? $accessKey : $code;
    $labels[$index] = lang_get($configKey . '_' . $accessKey);
  }
  return array('cfg' => $stringKeyCode, 'lbl' => $labels); 
}


function setDateTimeFormats($locale)
{
  global $tlCfg;

  if($tlCfg->locales_date_format[$locale])
  {
    $tlCfg->date_format = $tlCfg->locales_date_format[$locale];
  }

  if($tlCfg->locales_timestamp_format[$locale])
  {
    $tlCfg->timestamp_format = $tlCfg->locales_timestamp_format[$locale];
  }
}

/**
 * windowCloseAndOpenerReload()
 * will close a popup window and reload caller contents.
 */
function windowCloseAndOpenerReload()
{
  echo "<html><head></head><body>";
  echo "<script type='text/javascript'>";
  echo "window.opener.location.reload(true);";
  echo "window.close();";
  echo "</script></body></html>";
  exit;
}


/**
 *
 */
function setUpEnvForAnonymousAccess(&$dbHandler,$apikey,$rightsCheck=null,$opt=null)
{
  $my = array('opt' => array('setPaths' => false,'clearSession' => false));
  $my['opt'] = array_merge($my['opt'],(array)$opt);

  if($my['opt']['clearSession'])
  {
    $_SESSION = null;
  }

  doSessionStart($my['opt']['setPaths']);
  if( isset($_SESSION['locale']) && !is_null($_SESSION['locale']) )
  {
    setDateTimeFormats($_SESSION['locale']);
  } 
  doDBConnect($dbHandler);

  // @since 1.9.14
  $checkMode = 'paranoic'; 
  if(property_exists($rightsCheck->args, 'envCheckMode'))
  {
    $checkMode = $rightsCheck->args->envCheckMode;
  }

  switch($checkMode)
  {
    case 'hippie':
      $tk = array('testplan','testproject');
    break;

    default:
      // Refs #1416: a 64-char object api key is bound to ONE entity
      // (testproject or testplan). The paranoic primary is chosen from the
      // request shape (plan report -> testplan), but the key may belong to
      // the other entity; always keep the counterpart as a fallback candidate
      // so a testprojects.api_key plan report still initializes the anonymous
      // session (basehref included) instead of failing to render.
      $primary = (intval($rightsCheck->args->tplan_id) != 0) ? 'testplan' : 'testproject';
      $tk = ('testplan' == $primary)
          ? array('testplan','testproject')
          : array('testproject','testplan');
    break;
  }

  foreach($tk as $ak)
  {
    $item = getEntityByAPIKey($dbHandler,$apikey,$ak);
    if(!is_null($item))
    {
      break;
    }  
  }  

  $status_ok = false;
  if (!is_null($item)) {
    $_SESSION['lastActivity'] = time();
    $userObj = new tlUser();
    $_SESSION['currentUser'] = $userObj;
    $_SESSION['userID'] = -1;
    $_SESSION['locale'] = config_get('default_language');

    // Missing basehref happens for fresh anonymous sessions (api-key flow):
    // the viewer has no credentials, so bouncing to the login page would be a
    // dead end. Rebuild the base path (setPaths() recomputes it from the
    // effective home URL) so CSS/JS resolve and the public report renders.
    // Refs #1021: previously this branch did session_unset()/session_destroy()
    // and redirected to login.php?note=logout.
    //
    if(!isset($_SESSION['basehref']))
    {
      setPaths();
    }  

    if(!is_null($rightsCheck->method))
    {
      checkUserRightsFor($dbHandler,$rightsCheck->method,true);
    }
    $status_ok = true;
  }

  return $status_ok;
}

/**
 *
 */
function getEntityByAPIKey(&$dbHandler,$apiKey,$type)
{
  $debugMsg = 'Class:' . __CLASS__ . ' - Method: ' . __FUNCTION__;
  
  $tables = tlObjectWithDB::getDBTables(array('testprojects','testplans'));
  switch ($type) 
  {
    case 'testproject':
      $target = $tables['testprojects'];
    break;
    
    case 'testplan':
      $target = $tables['testplans'];
    break;

    default:
      throw new Exception("Aborting - Bad type", 1);
    break;
  }
  
  $sql = "/* $debugMsg */ " .
         " SELECT id FROM {$target} " .
         " WHERE api_key = '" . 
         $dbHandler->prepare_string($apiKey) . "'";
 
  $rs = $dbHandler->get_recordset($sql);
  return ($rs ? $rs[0] : null);
}

/**
 *
 *
 */
function checkAccess(&$dbHandler,&$userObj,$context,$rightsToCheck)
{
  // name of caller script
  $script = basename($_SERVER['PHP_SELF']); 
  $doExit = false;
  $action = 'any';
  $env = array('tproject_id' => 0, 'tplan_id' => 0);
  $env = array_merge($env, $context);
  foreach($env as $key => $val)
  {
    $env[$key] = intval($val);
  }  
  
  if( $doExit = (is_null($env) || $env['tproject_id'] == 0) )
  {
    logAuditEvent(TLS("audit_security_no_environment",$script), $action,$userObj->dbID,"users");
  }
   
  if( !$doExit ) {
    foreach($rightsToCheck->items as $verboseRight) {
      $status = $userObj->hasRight($dbHandler,$verboseRight,
                  $env['tproject_id'],$env['tplan_id'],true);
      if( ($doExit = !$status) && ($rightsToCheck->mode == 'and'))
      { 
        $action = 'any';
        logAuditEvent(TLS("audit_security_user_right_missing",$userObj->login,$script,$action),
                  $action,$userObj->dbID,"users");
        break;
      }
    }
  }

  if ($doExit)
  {   
    redirect($_SESSION['basehref'],"top.location");
    exit();
  }
}

/*
  function: getWebEditorCfg

  args:-

  returns:

*/
function getWebEditorCfg($feature='all')
{
  $cfg = config_get('gui');
  $defaultCfg = $cfg->text_editor['all'];
  $webEditorCfg = isset($cfg->text_editor[$feature]) ? $cfg->text_editor[$feature] : $defaultCfg;
  
  foreach($defaultCfg as $key => $value)
  {
    if(!isset($webEditorCfg[$key]))
    {
      $webEditorCfg[$key] = $defaultCfg[$key];
    }   
  } 
  return $webEditorCfg;
}

/**
 *
 */
function downloadXls($fname,$xlsType,$gui,$filePrefix)
{
  $sets = array();
  $sets['Xlsx'] = array('ext' => '.xlsx', 
                             'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
  $sets['Xls'] = array('ext' => '.xls', 
                          'Content-Type' => 'application/vnd.ms-excel');


  $dct = array('Content-Type' =>  $sets[$xlsType]['Content-Type']);
  $content = file_get_contents($fname);
  $f2d = $filePrefix . $gui->tproject_name . '_' . $gui->tplan_name . 
         $sets[$xlsType]['ext'];

  downloadContentsToFile($content,$f2d,$dct);
  unlink($fname);
  exit();    
}

/**
 * POC on papertrailapp.com
 */
function syslogOnCloud($message, $component = "web", $program = "TestLink") 
{
  $sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
  foreach(explode("\n", $message) as $line) 
  {
    $syslog_message = "<22>" . date('M d H:i:s ') . $program . ' ' . 
                      $component . ': ' . $line;
    socket_sendto($sock, $syslog_message, strlen($syslog_message), 0,
                  'logs5.papertrailapp.com', 11613);
  }
  socket_close($sock);
}

/**
 *
 */
function getSSODisable()
{
  return isset($_REQUEST['ssodisable']) ? 1 : 0;
}

/**
 *
 */
function tlSetCookie($ckObj) {
  $stdCk = config_get('cookie');

  foreach($ckObj as $prop => $value) {
    $stdCk->$prop = $value;
  }

  setcookie($stdCk->name, $stdCk->value, $stdCk->expire,$stdCk->path,
            $stdCk->domain,$stdCk->secure,$stdCk->httponly);
}


/**
 * Name of the cookie remembering whether the left side menu is collapsed.
 * Written by the menu frame, read here.
 */
function menuRailCookieName() {
  return config_get('cookie')->prefix . '_menuRail';
}


/**
 * Is the left side menu collapsed to its icon rail?
 *
 * Kept in a cookie so the frameset and the menu can both be rendered already
 * collapsed. Applying it from JavaScript after load would show the menu at
 * full width first and then snap it shut, which is what a test project switch
 * used to look like.
 */
function menuRailIsOn() {
  $ck = menuRailCookieName();
  return isset($_COOKIE[$ck]) && '1' == $_COOKIE[$ck];
}


/**
 * Get User Documentation
 * based on contribution by Eugenia Drosdezki
 *
 * Moved here from lib/general/mainPage.php (Refs #1555): the legacy dashboard
 * controller no longer defines it, but initUserEnv() still needs it to feed
 * $gui->docs on every page that renders the menu.
 */
function getUserDocumentation()
{
  $target_dir = '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'docs';
  $documents = null;

  if ($handle = opendir($target_dir))
  {
    while (false !== ($file = readdir($handle)))
    {
      clearstatcache();
      if (($file != ".") && ($file != ".."))
      {
        if (is_file($target_dir . DIRECTORY_SEPARATOR . $file))
        {
          $documents[] = $file;
        }
      }
    }
    closedir($handle);
  }
  return $documents;
}


/**
 *
 * $opt: skip map each element can be a map
 *         tplanForInit 
 *         tplanToGetEffectiveRole
 */
function initUserEnv(&$dbH, $context, $opt=null) {
  $args = new stdClass();
  $gui = new stdClass();

  $optDeep = array('skip' => array('tplanForInit' => false,
                                   'tplanToGetEffectiveRole' => false));
  $options = array('forceCreateProj' => false,
                   'initNavBarMenu' => false,
                   'caller' => 'not provided');
  if (null != $opt) {
    if( isset($opt['skip']) ) {
      $optDeep['skip'] = array_merge($optDeep['skip'],$opt['skip']);
    }

    foreach ($options as $key => $defa) {
      if (isset($opt[$key])) {
        $options[$key] = $opt[$key];
      }
    }
  }

  // Refs #609 hardening: normalize the session user. A stale/partial session
  // can carry a null or __PHP_Incomplete_Class payload here; every consumer
  // below (prjSet, tplanSet, effective role, grants builder) expects either a
  // usable tlUser or null, never a broken object.
  $args->user = ($_SESSION['currentUser'] ?? null) instanceof tlUser
    ? $_SESSION['currentUser'] : null;
  $k2l = array( 'tproject_id' => 0, 
                'current_tproject_id' => 0,
                'tplan_id' => 0);

  foreach($k2l as $pp => $vv) {
    $args->$pp = $vv;  
    if( isset($_REQUEST[$pp]) ) {
      $args->$pp = intval($_REQUEST[$pp]);
    } else if (null != $context && property_exists($context, $pp)) {
      $args->$pp = intval($context->$pp);      
    }
  } 
  $tprjMgr = new testproject($dbH);
  $guiCfg = config_get("gui");
  $opx = array('output' => 'map_name_with_inactive_mark',
               'field_set' => $guiCfg->tprojects_combo_format,
               'order_by' => $guiCfg->tprojects_combo_order_by);

  // Refs #609 hardening: no usable session user => no accessible projects.
  $gui->prjSet = ($args->user !== null)
    ? $tprjMgr->get_accessible_for_user($args->user->dbID, $opx) : null;
  $gui->prjQtyWholeSystem = $tprjMgr->getItemCount();
  $gui->zeroTestProjects = ($gui->prjQtyWholeSystem == 0);
  $args->zeroTestProjects = $gui->zeroTestProjects; 

  $args->userIsBlindFolded = 
    (is_null($gui->prjSet) || count($gui->prjSet) == 0) 
    && $gui->prjQtyWholeSystem > 0;
  if( $args->userIsBlindFolded ) {
    $args->current_tproject_id = 0;
    $args->tproject_id = 0;
    $args->tplan_id = 0;
  }


  // It's ok to get testproject context if 
  // we have the testplan id?
  // Can this be a potential security issue?
  // Can this create a non coherent situation on GUI?  
  if( $args->tproject_id == 0 ) {
    $args->tproject_id = key($gui->prjSet);
  }

  if( $args->current_tproject_id == 0 ) {
    $args->current_tproject_id = $args->tproject_id;
  }

  $gui->caller = isset($_REQUEST['caller']) ? trim($_REQUEST['caller']) : '';
  $gui->tproject_id = intval($args->tproject_id);
  $gui->current_tproject_id = intval($args->current_tproject_id);
  $gui->tplan_id = intval($args->tplan_id);

  $gui->countPlans = 0;

  if( $gui->tproject_id > 0 ) {
    // Force to avoid lot of processing
    $gui->hasTestCases = $gui->hasKeywords = true;

    $gui->num_active_tplans = $tprjMgr->getActiveTestPlansCount($args->tproject_id);

    // get Test Plans available for the user 
    // $gpOpt = array('output' => 'map');
    // Refs #609 hardening: null-safe when the session user is unusable.
    $gpOpt = null;
    $gui->tplanSet = ($args->user !== null)
      ? (array)$args->user->getAccessibleTestPlans($dbH,$args->tproject_id,$gpOpt)
      : array();
    $gui->countPlans = count($gui->tplanSet);
  
    /* 20191212 - will remove because have created issues
       with IVU, and I not sure anymore of usefulness 
    if (false == $optDeep['skip']['tplanForInit'] || $args->tplan_id <= 0) {
      $gui->tplan_id = $args->tplan_id = (int)doTestPlanSetup($gui);
    }
    */
    if ($args->tplan_id <= 0) {
      $gui->tplan_id = $args->tplan_id = (int)doTestPlanSetup($gui);
    }
  } 

  $doInitUX = ($args->tproject_id > 0) || $options['forceCreateProj']; 
  $gui->grants = null;
  $gui->access = null;
  $gui->showMenu = null;
  $gui->activeMenu = setSystemWideActiveMenuOFF();

  /*
  if ($options['caller'] != 'not provided') {
    echo '<br> 1509 - caller => ' . $options['caller'] . '<br>';  
  }
  */

  if( $doInitUX ) {
    // echo 'doInitUX<br>';
    $gui->grants = getGrantSetWithExit($dbH,$args,$tprjMgr,$options);
    $gui->access = getAccess($gui);
    $gui->showMenu = getMenuVisibility($gui);

  /*
  if ($options['caller'] != 'not provided') {
    echo '<br> 1509 - caller => ' . $options['caller'] . '<br>';  
  }
  */
  } elseif( $args->userIsBlindFolded ) {
    // Projects exist but the user cannot access any (blindfolded).
    // Show at least System + Projects so the user can see the interface
    // and request access — same pattern as the zero-project case.
    $gui->showMenu = getFirstLevelMenuStructure();
    $gui->showMenu['dashboard'] = true;
    $gui->showMenu['projects'] = true;
    $gui->showMenu['system'] = true;
    $gui->countPlans = 0;
    if( is_null($gui->grants) ) {
      // Refs #846: start from the FULL grant shape (emptyMenuGrants gives
      // every key aside.tpl reads, defaulted to 'no'), then enable the same
      // system-wide admin entries as before so a rights-less user can reach
      // the System/Projects screens and request access. Building a partial
      // object here previously left configuration/modify_tc/view_tc/etc.
      // undefined, and the unguarded $menuGrants-><prop> reads in
      // gui/templates/dashio/aside.tpl raised E_WARNING on every login.
      $gui->grants = TLSmarty::emptyMenuGrants();
      $gui->grants->event_viewer = "yes";
      $gui->grants->user_mgmt = "yes";
      $gui->grants->cfield_management = "yes";
      $gui->grants->project_edit = "yes";
      $gui->grants->tproject_user_role_assignment = "yes";
      $gui->grants->keywords_view = "yes";
      $gui->grants->issuetracker_management = "yes";
      $gui->grants->codetracker_management = "yes";
      $gui->grants->issuetracker_view = "yes";
      $gui->grants->codetracker_view = "yes";
      $gui->grants->plugin_management = "yes";
      $gui->grants->project_inventory_view = 0;
      $gui->grants->project_inventory_management = 0;
    }
    $gui->access = getAccess($gui);
  } elseif( $gui->zeroTestProjects ) {
    // No test projects exist - show at least Projects and System menus
    // so the user can create a project and access admin functions.
    $gui->showMenu = getFirstLevelMenuStructure();
    $gui->showMenu['dashboard'] = true;
    $gui->showMenu['projects'] = true;
    $gui->showMenu['system'] = true;
    $gui->countPlans = 0;
    // Real grants from the user's global role - NOT hardcoded admin rights.
    // forceCreateProj=false: the create-project redirect is the mainframe's
    // job (doInitUX path); the aside must render, never redirect.
    // Refs #483
    $gui->grants = getGrantSetWithExit($dbH,$args,$tprjMgr,
                                       array('forceCreateProj' => false));
    $gui->access = getAccess($gui);
  }
  
  // Get Role Description to display.
  // This means get Effective Role that has to be calculated
  // using current test project & current test plan
  //
  // SKIP is useful if you want to consider role only
  // at test project level.
  //
  $tplan_id = $gui->tplan_id;
  if( $optDeep['skip']['tplanToGetEffectiveRole'] ) {
    $tplan_id = null;      
  } 

  // Refs #609 hardening: fall back to an anonymous-looking identity when the
  // session user is unusable, instead of fataling on method calls on null.
  // Refs #985: the effective role object itself can also be null (account with
  // users.role_id = 0 and no matching project/plan role), so guard it too.
  if( $args->user !== null ) {
    $eRoleObj = $args->user->getEffectiveRole($dbH,$gui->tproject_id,$tplan_id);
    $gui->whoamiName = $args->user->getDisplayName();
    $gui->whoamiRole = is_object($eRoleObj) ? $eRoleObj->getDisplayName() : '';
  } else {
    $gui->whoamiName = '';
    $gui->whoamiRole = '';
  }

  $gui->launcher = $_SESSION['basehref'] . 
    'lib/general/frmWorkArea.php';

  $gui->docs = config_get('userDocOnDesktop') ? getUserDocumentation() : null;

  $secCfg = config_get('config_check_warning_frequence');
  $gui->securityNotes = '';
  if( (strcmp($secCfg, 'ALWAYS') == 0) || 
        (strcmp($secCfg, 'ONCE_FOR_SESSION') == 0 && !isset($_SESSION['getSecurityNotesOnMainPageDone'])) ) {
    $_SESSION['getSecurityNotesOnMainPageDone'] = 1;
    $gui->securityNotes = getSecurityNotes($dbH);
  }  
  
  $gui->tprojOpt = $tprjMgr->getOptions($args->tproject_id);
  $gui->opt_requirements = 
    isset($gui->tprojOpt->requirementsEnabled) ? 
    $gui->tprojOpt->requirementsEnabled : null; 

  getActions($gui,$_SESSION['basehref']);

  if( $gui->current_tproject_id == null || 
    trim($gui->current_tproject_id) == '' ) {
  }

  $gui->logo = $_SESSION['basehref'] . TL_THEME_IMG_DIR .
               config_get('logo_navbar');
        

  $ft = 'form_token';             
  $gui->$ft = isset($args->$ft) ? $args->$ft : 0;
  if ($gui->$ft == 0 && isset($_REQUEST[$ft])) {
    $gui->$ft = $_REQUEST[$ft];
  }               
  $gui->treeFormToken = $gui->form_token;

  return array($args,$gui,$tprjMgr);
}

/**
 *
 * Actions for left side menu
 *
 */
function getActions(&$gui,$baseURL) {
  $bb = "{$baseURL}lib";

  $tproject_id = 0;
  if( property_exists($gui,'tproject_id')) {
    $tproject_id = intval($gui->tproject_id);
  }
  $ctx = "tproject_id={$tproject_id}";

  $tplan_id = 0;
  if( property_exists($gui,'tplan_id')) {
    $tplan_id = intval($gui->tplan_id);
  }
  $ctx .= "&tplan_id={$tplan_id}";

  $actions = new stdClass();

  // TestLink Error page (modernized error.php + dashio/feedback/error.tpl) -
  // Refs #1895. A non-menu system page, so there is no ASIDE entry; this action
  // exists so any caller can build the deep link without hardcoding the path.
  // error.php is now a 302 shim forwarding ?code= to this screen.
  $actions->errorPage = "/gui/templates/feedback/error.html";
  // Generic Info / Notice page (modernized workAreaSimple.tpl) - Refs #1899.
  // Reached from doDBConnect() (fatal DB failure) and displayInfo() (report
  // document error); a non-menu system page, so there is no ASIDE entry. The
  // action exists so callers can build the deep link without hardcoding it.
  $actions->infoPage = "/gui/templates/feedback/info.html";
  // "No access to feature" page (modernized dashio/feedback/noaccesstofeature.tpl)
  // - Refs #1902. Reached from tlUser::checkGUISecurityClearance() on a right
  // failure; a non-menu system page, so there is no ASIDE entry. The action
  // exists so callers can build the deep link without hardcoding the path.
  $actions->noAccessPage = "/gui/templates/feedback/noAccess.html";
  $actions->events = "/gui/templates/eventviewer/eventviewer.html?{$ctx}";
  // Standalone Event Info popup (modernized lib/events/eventinfo.php) - Refs
  // #1556. Opened in a new window from the Event Viewer row detail; the BFF
  // enforces mgt_view_events and the legacy controller redirects here.
  $actions->eventInfo = "/gui/templates/eventviewer/eventinfo.html?{$ctx}";
  // Configuration Check / Security Notes (Refs #1814): the notes getSecurityNotes()
  // computed on every legacy page and no 2.0.1 screen rendered. Reached from the
  // Dashboard banner; this action exists so any caller can build the deep link
  // without hardcoding the path.
  $actions->configCheck = "/gui/templates/conf/configCheck.html?{$ctx}";
  $actions->rolesView = "/gui/templates/usermanagement/rolesView.html?{$ctx}";

  // Role Create/Edit modernized screen (Dashio standalone page) - Refs #1898.
  // Replaces the legacy lib/usermanagement/rolesEdit.php renderer (the last
  // full legacy Smarty screen in the User Management area) which was only
  // reachable through its doAction=create|edit|duplicate deep links
  // (rolesView.tpl / tabsmenu.tpl), while the modern Role Manager offered
  // create/edit only as an inline modal. The legacy right (checkRights() =
  // hasRight("role_management")) is enforced by api/rolesedit on every route;
  // the legacy controller is now a session-guarded redirect shim.
  $actions->rolesEdit = "/gui/templates/usermanagement/rolesEdit.html?{$ctx}";

  $actions->usersAssign = "/gui/templates/usermanagement/usersAssignProject.html?{$ctx}";

  $actions->usersAssignPlan = "/gui/templates/usermanagement/usersAssignPlan.html?{$ctx}";

  $actions->userMgmt = "/gui/templates/usermanagement/usersView.html?{$ctx}";

  // User Create/Edit modernized screen (Dashio standalone page) - Refs #1880.
  // Replaces the legacy lib/usermanagement/usersEdit.php renderer - the LAST
  // full legacy Smarty screen still served in the User Management area - which
  // was only reachable through its do_action create|edit deep links while the
  // modern User Manager offered create/edit only as an inline modal (no
  // addressable URL to hand a legacy link over to). The legacy right
  // (checkRights() = hasRight("mgt_users")) is enforced by api/usersedit on
  // every route; the legacy controller is now a session-guarded redirect shim.
  $actions->usersEdit = "/gui/templates/usermanagement/usersEdit.html?{$ctx}";

  $actions->userInfo = "/gui/templates/usermanagement/userInfo.html?{$ctx}";
  // Test Project Management modernized screen (Dashio standalone page) -
  // Refs #640. Legacy right (mgt_modify_product) is enforced by the BFF on
  // every route; the legacy controller was retired by #992.
  $actions->projectView = "/gui/templates/projectsView.html?{$ctx}";
  // The dashboard (main view) loaded into the main frame - same target as the
  // header logo (index.php). Refs #863.
  $actions->dashboard = "/gui/templates/mainpage/mainPage.html?{$ctx}";
  // Test Project Information viewer (modernized archiveData.php?edit=testproject)
  // - Refs #923. Standalone Dashio screen backed by api/projectinfo; used when
  // a caller needs the read-only project info view (e.g. the "home" right pane
  // of frmWorkArea.php and the info icon on Test Project Management rows).
  $actions->projectInfo = "/gui/templates/projects/projectInfoView.html?{$ctx}";
  // Fix Test Plans repair utility (modernized lib/project/fix_tplans.php) -
  // Refs #1540. Standalone Dashio screen backed by api/fixplans; reassigns
  // orphan test plans/builds to a valid test project. Legacy right
  // (mgt_modify_product) is enforced by the BFF on every route.
  $actions->fixTPlans = "/gui/templates/projects/fixTPlans.html?{$ctx}";

  $actions->cfAssignment = "/gui/templates/cfields/cfieldsAssignView.html?{$ctx}";
  $actions->cfieldsView = "/gui/templates/cfields/cfieldsView.html?{$ctx}";
  $actions->cfieldsExchange = "/gui/templates/cfields/cfieldsExchange.html?{$ctx}";
  // Custom Fields usage inventory + XML transfer hub (Refs #2048): net-new
  // Dashio screen backed by api/cfieldstransfer (info/usage/export/import).
  // The two legacy renderers lib/cfields/cfieldsImport.php and
  // cfieldsExport.php are now session-guarded, non-mutating 302 shims.
  $actions->cfieldsTransfer = "/gui/templates/cfields/cfieldsTransfer.html?{$ctx}";
  // Custom Field Editor (create / edit / delete of a definition), modernized in
  // Refs #1812. Legacy controller lib/cfields/cfieldsEdit.php (+ cfieldsEdit.tpl
  // + cfieldsEditJS.tpl, 505 lines) is now a session-guarded 302 shim onto this
  // deep-linkable popup; the legacy checkRights() (cfield_management) is
  // enforced by api/cfieldsedit on every route.
  $actions->cfieldsEdit = "/gui/templates/cfields/cfieldsEdit.html?{$ctx}";
  // Custom field assignment to a test project (attach / detach / re-order /
  // display location / the three booleans), modernized in Refs #1816. The
  // legacy controller lib/cfields/cfieldsTprojectAssign.php and its two .tpl
  // copies were deleted by #1004; api/cfieldstproject is now the only writer
  // and enforces cfield_management on the ADDRESSED project (the legacy
  // checkRights() had no project scope at all) and proves every submitted
  // custom field id.
  $actions->cfieldsTprojectAssign = "/gui/templates/cfields/cfieldsTprojectAssign.html?{$ctx}";

  $actions->keywordsView = "/gui/templates/keywords/keywordsView.html?{$ctx}";
  // Keyword create/edit/create-and-link dialog, modernized in Refs #1599.
  // Legacy controller lib/keywords/keywordsEdit.php (+ keywordsEdit.tpl) is now
  // a session-guarded 302 shim onto this popup; the legacy AND-mode rights gate
  // (mgt_modify_key AND mgt_view_key at test-project level) is enforced by the
  // BFF api/keywordsedit on every route.
  $actions->keywordsEdit = "/gui/templates/keywords/keywordsEdit.html?{$ctx}";
  // Keyword XML/CSV Export + Import gateway, modernized in Refs #1615. The
  // legacy pair lib/keywords/keywordsExport.php + keywordsImport.php (and their
  // dashio/tl-classic templates) is now a pair of session-guarded 302 shims
  // onto this screen. The legacy split rights gate (mgt_view_key for the
  // export flow, mgt_modify_key for the import flow) is enforced per action by
  // the BFF api/keywordsxml.
  $actions->keywordsExport = "/gui/templates/keywords/keywordsExport.html?{$ctx}";
  // Attachment Delete popup, modernized in Refs #1638. The legacy controller
  // lib/attachments/attachmentdelete.php (+ dashio/attachments/attachmentdelete.tpl,
  // which deleted the file on a plain GET) is now a session-guarded 302 shim
  // onto this popup; deleteAttachment_onClick() in
  // gui/javascript/testlink_library.js and the inc_attachments.tpl callers open
  // it with ?id=&table=&fk_id= so the BFF can prove the attachment belongs to
  // the object in context. The legacy rights gate
  // (config_get('attachments')->enabled) lives in api/attachmentsdelete.
  $actions->attachmentDelete = "/gui/templates/attachments/attachmentDelete.html?{$ctx}";
  // Attachment Download popup + stream, modernized in Refs #1794. The legacy
  // controller lib/attachments/attachmentdownload.php (+ dashio/attachments/
  // attachment404.tpl) streamed the raw bytes with NO authorization beyond
  // "attachments enabled" - any authenticated user could read any attachment
  // by guessing its id, and a failure answered a bare legacy 404 page. The
  // popup gui/templates/attachments/attachmentDownload.html now shows the
  // metadata / owner context and links to the authorized stream; the owner is
  // resolved from the STORED fk_table/fk_id row and gated with the shared
  // api/_attachauth.php right sets (Refs #1768 parity).
  $actions->attachmentDownload = "/gui/templates/attachments/attachmentDownload.html?{$ctx}";
  $actions->platformsView = "/gui/templates/platforms/platformsView.html?{$ctx}";
  // Platform Create/Edit modernized screen (Dashio standalone page) - Refs #1871.
  // Replaces the legacy lib/platforms/platformsEdit.php renderer (a standalone
  // form reached through the do_action create|edit query-string for the same
  // project) that the Platforms Management screen only exposed through an
  // inline modal and had no deep-linkable page. The legacy right
  // (checkRights() = hasRightOnProj("platform_management")) is enforced by
  // api/platformedit on every route. Lives inside the tproject_id context so
  // the Aside link carries the current project.
  $actions->platformEdit = "/gui/templates/platforms/platformsEdit.html?{$ctx}";
  $actions->platformsExport = "/gui/templates/platforms/platformsExport.html?{$ctx}";
  // Import Platforms screen - Refs #1632. Replaces lib/platforms/platformsImport.php
  // (+ gui/templates/dashio/platforms/platformsImport.tpl), which was the last
  // fully legacy standalone screen in the Platforms area: the modern
  // Platforms Management screen only had an inline import modal and no
  // deep-linkable page, and the export twin had a link switch (#1583) while the
  // import side had none. The legacy right (checkRights() =
  // hasRightOnProj("platform_management")) is enforced by api/platformsimport.
  $actions->platformsImport = "/gui/templates/platforms/platformsImport.html?{$ctx}";
  $actions->issueTrackerView = "/gui/templates/issuetracker/issuetrackerView.html?{$ctx}";
  $actions->codeTrackerView = "/gui/templates/codetracker/codetrackerView.html?{$ctx}";
  // Requirement Management Systems modernized screen (Dashio standalone
  // page) - Refs #980. Legacy rights (reqmgrsystem_view/reqmgrsystem_management)
  // are enforced by the BFF on every route; the legacy controller
  // lib/reqmgrsystems/reqMgrSystemView.php keeps the same checks.
  $actions->reqMgrSystemView = "/gui/templates/reqmgrsystems/reqMgrSystemView.html?{$ctx}";
  // Requirement Monitors popup modernized screen (Dashio standalone page) -
  // Refs #1780. Replaces the legacy "Monitor set" lightbox
  // gui/templates/dashio/requirements/reqMonitors.tpl, which was a single-column
  // DataTable auto-loading lib/ajax/requirements/getreqmonitors.php. That
  // endpoint checked the SESSION only (testlinkInitPage) and read item_id
  // straight out of $_REQUEST, so any authenticated user could enumerate the
  // logins of the users monitoring a requirement of ANY test project. The legacy
  // include itself was gated on monitor_requirement; the new BFF additionally
  // enforces mgt_view_req OR mgt_modify_req on the OWNING test project, derived
  // from requirements.srs_id -> req_specs.testproject_id, so the list can no
  // longer leak across projects.
  $actions->reqMonitors = "/gui/templates/requirements/reqMonitors.html?{$ctx}";
  // Requirement Management System EDITOR modernized screen (Dashio standalone
  // page) - Refs #1727. The list screen (#980) only inlined create/edit as a
  // modal; the legacy controller lib/reqmgrsystems/reqMgrSystemEdit.php (+ its
  // dashio / tl-classic reqMgrSystemEdit.tpl) was the last live legacy renderer
  // left in lib/ with no modern twin. The same single legacy right
  // (reqmgrsystem_management, checkRights()) is enforced on every route of
  // api/reqmgrsystemedit, together with session + same-origin guards the legacy
  // POST form never had. lib/reqmgrsystems/reqMgrSystemEdit.php is kept as a
  // session-guarded 302 shim onto this screen, so an old
  // ?doAction=edit&id=<n> bookmark still resolves.
  $actions->reqMgrSystemEdit = "/gui/templates/reqmgrsystems/reqMgrSystemEdit.html?{$ctx}";
  // Install/Upgrade check modernized screen (Dashio standalone page) - Refs #797.
  // Replaces the legacy upgrade landing (install/index.php); the BFF
  // (api/install) reports config/DB/schema/security status. Aside visibility
  // gated by menuGrants->configuration in aside.tpl.
  $actions->installView = "/gui/templates/install/installView.html?{$ctx}";
  // Plugin Management modernized screen (Dashio standalone page) - Refs #636.
  // Legacy right (mgt_plugins) is enforced by the BFF on every route; the
  // legacy controller lib/plugins/pluginView.php (removed in #984) kept the
  // same check.
  $actions->pluginView = "/gui/templates/plugins/pluginView.html?{$ctx}";
  // Learn Testing hub modernized screen (Dashio standalone page) - Refs #1060.
  // Curated learning tracks backing the Documentation section's second entry;
  // the BFF (api/learntesting) enforces session auth + same-origin on every
  // route. Unlike the legacy Documentation hub it is reachable in-context so
  // its cards can deep-link the current project/plan screens.
  $actions->learnTesting = "/gui/templates/documentation/learnTesting.html?{$ctx}";
  // Accessibility Resources hub modernized screen (Dashio standalone page) -
  // Refs #1059. Curated accessibility learning/WCAG resource catalogue backing
  // the Documentation section's third entry; the BFF (api/accessibilityresources)
  // enforces session auth + same-origin on every route and returns i18n KEYS only.
  $actions->accessibilityResources = "/gui/templates/documentation/accessibilityResources.html?{$ctx}";
  // ISTQB Syllabus hub modernized screen (Dashio standalone page) - Refs #1053.
  // Official ISTQB certification reference + CTFL v4.0 syllabus backing the
  // Documentation section's fourth entry; the BFF (api/istqb) enforces session
  // auth + same-origin on every route and returns i18n KEYS only.
  $actions->istqbSyllabus = "/gui/templates/documentation/istqbSyllabus.html?{$ctx}";
  // Accessibility Audit / a11y gaps review (Dashio standalone page) - Refs #1055.
  // Returns WCAG 2.2 conformance review with per-criterion status.
  $actions->accessibilityAudit = "/gui/templates/documentation/accessibilityAudit.html?{$ctx}";
  // REST API Reference hub modernized screen (Dashio standalone page) -
  // Refs #1937 (parent #1072). Catalogues every api/** BFF module, the shared
  // auth/error contract and the CI/CD publish endpoint; the BFF
  // (api/apireference) enforces session auth + same-origin on every route and
  // returns i18n KEYS only.
  $actions->apiReference = "/gui/templates/documentation/apiReference.html?{$ctx}";
  // OpenAPI Specification viewer modernized screen (Dashio standalone page) -
  // Refs #1944 (parent #1072). Generates and serves the machine-readable
  // OpenAPI 3.1 document for the BFF layer (JSON/YAML download + in-page
  // browser); the BFF (api/openapi) enforces session auth + same-origin on
  // every route and returns i18n KEYS only for the screen labels.
  $actions->openApiSpec = "/gui/templates/documentation/openApiSpec.html?{$ctx}";
  // CI/CD Integration hub modernized screen (Dashio standalone page) -
  // Refs #1940 (parent #1064). Documents the API-based publish workflow, the
  // supported result formats, the auth options and copy-ready example pipelines
  // that call the sibling publish endpoint (api/cicdpublish); the BFF
  // (api/cicd) enforces session auth + same-origin on every route and returns
  // i18n KEYS + catalogue DATA only.
  $actions->cicdHub = "/gui/templates/documentation/cicdHub.html?{$ctx}";
  // Webhook subscriptions manager modernized screen (Dashio standalone page) -
  // Refs #1946 (parent #1072). Project-scoped outbound integrations with signed
  // test deliveries; the BFF (api/webhooks) enforces session auth + same-origin
  // and mgt_view_tc (reads) / mgt_modify_tc (writes) on the ADDRESSED project.
  $actions->webhooks = "/gui/templates/system/webhooks.html?{$ctx}";
  // Apache SOLR integration modernized screen (Dashio standalone page) -
  // Refs #1950 (parent #1087). Project-scoped SOLR connection (endpoint, core,
  // timeout), a real connection test and a search preview; the BFF (api/solr)
  // enforces session auth + same-origin and mgt_view_tc (reads) /
  // mgt_modify_tc (writes) on the ADDRESSED project.
  $actions->solrIntegration = "/gui/templates/system/solrIntegration.html?{$ctx}";
  // API Access Tokens manager (Dashio standalone page) - Refs #1958 (parent
  // #1072). Personal token (users.script_key) for every user + per-plan API
  // keys (testplans.api_key) for callers holding testplan_planning; backed by the
  // api/apitokens BFF.
  $actions->apiTokens = "/gui/templates/system/apiTokens.html?{$ctx}";
  // Refs #1959: Koa11y Accessibility Scan Results (net-new).
  $actions->a11yScans = "/gui/templates/accessibility/a11yScans.html?{$ctx}";

  // Requirement Overview modernized screen (Dashio standalone page) - Refs #566
  $actions->reqOverView = "/gui/templates/requirements/reqOverview.html?{$ctx}";
  $actions->reqMonOverView = "/gui/templates/requirements/reqMonitorOverview.html?{$ctx}";
  $actions->reqMilestones = "/gui/templates/requirements/reqMilestones.html?{$ctx}";
  // Quality Objectives & Risk Traceability Matrix (Dashio standalone page) -
  // Refs #1280. Right (mgt_view_req / mgt_modify_req) enforced by the BFF on
  // every route; aside visibility gated by aside.tpl via menuGrants.
  $actions->qualityObjectives = "/gui/templates/requirements/qualityObjectives.html?{$ctx}";
  // Test Review / Static-testing Workflow (Dashio standalone page) - Refs #1279.
  // Net-new ISTQB static-testing module (no legacy twin): gives test cases and
  // requirements a peer-review lifecycle (reviewer + comments + decision) and a
  // pending-review dashboard. Rights (mgt_view_tc / mgt_view_req for reads,
  // mgt_modify_tc / mgt_modify_req for writes) are enforced by the BFF
  // api/reviews on every route.
  $actions->reviews = "/gui/templates/reviews/reviews.html?{$ctx}";
  // Test Data Management - Test Data Sets registry (Dashio standalone page) -
  // Refs #1927, parent feature #1069. Net-new module (no legacy twin):
  // project-scoped, versioned test data sets with data-type, PII
  // classification + masking rule, sample payload, notes and an optional link
  // to a test case. Rights (mgt_view_tc / mgt_modify_tc for reads, mgt_modify_tc
  // for writes) are enforced by the BFF api/testdata on every route.
  $actions->testDataSets = "/gui/templates/testdata/testDataSets.html?{$ctx}";
  // Test Environments registry (Dashio standalone page) - Refs #1928, parent
  // feature #1070. Net-new module (no legacy twin): first-class, project-scoped
  // environment definitions (dev / QA / staging / preprod / production-like)
  // with availability status, browser-device-OS, base URL, owner, version /
  // build, service dependencies and notes. Rights (mgt_view_tc / mgt_modify_tc
  // for reads, mgt_modify_tc for writes) are enforced by the BFF
  // api/environments on every route.
  $actions->testEnvironments = "/gui/templates/environments/testEnvironments.html?{$ctx}";
  // Risk-Based Testing registry (Dashio standalone page) - Refs #1930, parent
  // feature #1066. Net-new module (no legacy twin): project-scoped risks with
  // impact / likelihood / severity / priority, a DERIVED risk level, status,
  // owner, mitigation and optional links to a requirement and a test case.
  // Rights (mgt_view_tc / mgt_modify_tc for reads, mgt_modify_tc for writes)
  // are enforced by the BFF api/risk on every route.
  $actions->riskRegister = "/gui/templates/risk/riskRegister.html?{$ctx}";
  // Risk Coverage Matrix (Dashio standalone page) - Refs #1951, parent feature
  // #1066. Net-new module (no legacy twin): the READ ONLY coverage report over
  // the risks of the registry - coverage of the linked test case / requirement,
  // residual risk after execution, the high risk / low coverage worklist and
  // the release verdict. Rights (mgt_view_tc / mgt_modify_tc for reads) are
  // enforced by the BFF api/riskcoveragematrix on every route.
  $actions->riskCoverageMatrix = "/gui/templates/risk/riskCoverageMatrix.html?{$ctx}";
  // Exploratory Testing Sessions registry (Dashio standalone page) - Refs
  // #1934, parent feature #1071. Net-new module (no legacy twin): project-
  // scoped exploratory sessions with charter, status, time box, tester,
  // session date, environment, purpose, notes and defect references. Rights
  // (mgt_view_tc / mgt_modify_tc for reads, mgt_modify_tc for writes) are
  // enforced by the BFF api/exploratory on every route.
  $actions->exploratorySessions = "/gui/templates/exploratory/exploratorySessions.html?{$ctx}";
  // Test Closure (Dashio standalone page) - Refs #1278.
  // Net-new ISTQB closure-phase module (no legacy twin): lessons learned,
  // closure checklist/summary/archive reference, a printable closure report and
  // the closure state that freezes the plan outcome. Read/write rights are
  // enforced by the BFF api/testclosure on every route.
  $actions->testClosure = "/gui/templates/plans/testClosure.html?{$ctx}";
  // Non-Functional Requirements per-type management (Dashio standalone page) -
  // Refs #1462. Rights (mgt_view_req / mgt_modify_req) enforced by the BFF
  // api/nfr on every route; aside visibility gated by aside.tpl via menuGrants.
  $actions->nfrRequirements = "/gui/templates/requirements/nfrRequirements.html?{$ctx}";
  // Per-type Non-Functional Requirements screens (Dashio standalone pages) -
  // Refs #1470, #1462. One CRUD screen api/nfrtype per NFR type; rights
  // (mgt_view_req / mgt_modify_req) enforced by the BFF on every route; aside
  // visibility gated by aside.tpl via menuGrants (reqs_view).
  foreach (array('performance','security','usability','accessibility','compatibility','reliability','maintainability') as $nfrt) {
    $actions->{'nfr' . ucfirst($nfrt)} =
      "/gui/templates/requirements/nfrTypeView.html?type={$nfrt}&{$ctx}";
  }
  $actions->tcSearch = "/gui/templates/search/searchView.html?{$ctx}";
  $actions->tcSearchForm = "/gui/templates/testcases/tcSearchForm.html?{$ctx}";
  $actions->tcQuickSearch = "/gui/templates/search/searchQuickView.html?{$ctx}";
  // Refs #2000: Test Cases Created per User report. The earlier modern screen
  // tcCreatedPerUserOnTestProject.html is superseded by tcCreatedPerUser.html,
  // which is backed by api/tccreatedperuser.
  $actions->tcCreatedUser = "/gui/templates/results/tcCreatedPerUser.html?{$ctx}";
  $actions->testAutomationSpec = "/gui/templates/results/testAutomationSpec.html?{$ctx}";
  $actions->assignReq = "/gui/templates/requirements/assignReqs.html?{$ctx}";
  $actions->inventoryView = "/gui/templates/inventory/inventoryView.html?{$ctx}";

  // Test Specification (editTc) modernized screen - tree & editor
  $actions->testSpec = "/gui/templates/testcases/testSpec.html?{$ctx}";

  // Refs #1660: Reorder Test Cases popup. This is the modern home of the
  // legacy reorder paths of the ExtJS test-specification tree frame
  // (lib/testcases/listTestCases.php + gui/templates/dashio/testcases/
  // tcTree.tpl): the drag-drop backend lib/ajax/dragdroptprojectnodes.php
  // and the btn_reorder_testcases_alpha / btn_reorder_testcases_externalid
  // toolbar of lib/testcases/containerEdit.php. Both legacy files are now
  // session-guarded 302 shims to this page, which talks to api/tcreorder -
  // the BFF enforces mgt_modify_tc on the OWNING test project and proves every
  // submitted node id to be a test case of the addressed container, closing
  // the unauthenticated-authorization hole the legacy drag-drop had.
  // Initialized up-front so aside/tools rendering without an active test
  // project (tproject_id = 0) never emits an undefined-property warning.
  $actions->tcReorder = null;
  if ($tproject_id > 0 && !empty($_SESSION['userID'])) {
    $actions->tcReorder = "/gui/templates/testcases/tcReorder.html?{$ctx}";
  }

  // Refs #1740: Move / Reorder Test Suites - modern home of the legacy generic
  // tree drag-and-drop endpoint lib/ajax/dragdroptreenodes.php
  // (doAction=changeParent|doReorder). That endpoint was ORPHANED dead code:
  // no template/screen/JS referenced it, so it had never been reviewed. It
  // called only testlinkInitPage() (NO hasRight), read $_REQUEST (so a plain GET
  // mutated the tree) and never proved a submitted node id belonged to the
  // caller's project - any authenticated session could re-parent or renumber
  // any nodes_hierarchy row of ANY test project. api/suitemove enforces
  // mgt_modify_tc on the OWNING project and proves every id to be a test suite
  // of it. Its suite-level capability had no modern twin at all: tcReorder
  // (#1660) only accepts test cases and reqTreeReorder (#1681) only
  // requirements, so moving a SUITE under another suite had no authorized UI.
  $actions->suiteMove = null;
  if ($tproject_id > 0 && !empty($_SESSION['userID'])) {
    $actions->suiteMove = "/gui/templates/testcases/suiteMove.html?{$ctx}";
  }

  // Refs #1852: Test Suite Create / Edit / Delete - modern home of the three
  // legacy modes of lib/testcases/containerEdit.php
  // (caller=create|edit|delete -> gui/templates/dashio/testcases/containerNew.tpl
  // + containerView.tpl), whose $this->tplMgr and $this->containerMgr-less
  // form rendering had been reduced to a bare name/details modal in
  // api/suiteview: the test-suite DESIGN custom fields were never rendered and
  // never saved (design_values_to_db() was never called) and the legacy
  // delete_executed_testcases gate on removal was absent, so a suite holding
  // executed test cases could be deleted outright. suiteEdit.html is the one
  // screen for all three modes; api/suiteedit re-derives the test project from
  // the node, enforces mgt_modify_tc on the OWNING project and the deletion
  // right, and the confirm dialog names the nested suites / test cases that
  // go with the suite.
  $actions->suiteEdit = null;
  $actions->suiteCreate = null;
  $actions->suiteDelete = null;
  if ($tproject_id > 0 && !empty($_SESSION['userID'])) {
    $base = "/gui/templates/testcases/suiteEdit.html?{$ctx}";
    $actions->suiteEdit = $base . "&mode=edit&container_id=0&suite_id=0";
    $actions->suiteCreate = $base . "&mode=create&container_id={$tproject_id}&suite_id=0";
    $actions->suiteDelete = $base . "&mode=delete&container_id=0&suite_id=0";
  }

  // Refs #1671: Reorder Test Steps - modern home of the legacy step-reorder
  // endpoint lib/ajax/stepReorder.php, which in 1.9.20 was the only backend of
  // the TableDnD drag-and-drop of the steps of a test case version and had NO
  // authorization check at all (it also accepted GET, so it was CSRF-able, and
  // never proved the submitted step ids to belong to the edited version).
  // Opened without a version id, the screen shows its version picker; the test
  // case content screen passes ?tcversion_id= straight from the version card.
  $actions->tcStepReorder = null;
  if ($tproject_id > 0 && !empty($_SESSION['userID'])) {
    $actions->tcStepReorder = "/gui/templates/testcases/tcStepReorder.html?{$ctx}";
  }

  // Refs #1724: Duplicate Name Check - modern replacement for the two legacy
  // AJAX name-uniqueness backends, lib/ajax/checkNodeDuplicateName.php (the
  // generic node check that served the test suite / test case forms: NO rights
  // check at all and no project scope) and lib/ajax/checkDuplicateName.php
  // (gated on the GLOBAL mgt_view_tc right, so it enumerated names in every
  // test project). The modern screen talks to api/namecheck, which proves the
  // parent node belongs to the resolved test project BEFORE answering and
  // requires mgt_view_tc OR mgt_modify_tc on it. The check is a warning only,
  // never a save gate - exact legacy behaviour.
  $actions->nameCheck = null;
  if ($tproject_id > 0 && !empty($_SESSION['userID'])) {
    $actions->nameCheck = "/gui/templates/testcases/nameCheck.html?{$ctx}";
  }

  // Refs #1587: Remote Test Automation Execution (legacy lib/testcases/
  // tcExecute.php, the last standalone lib/testcases controller without a
  // modern twin). The modern screen talks to api/tcautoexec, which enforces
  // mgt_view_tc on the owning test project on every route; the legacy
  // controller is now a session-guarded redirect to this page.
  $actions->tcAutoExec = "/gui/templates/testcases/tcAutoExec.html?{$ctx}";

  // Refs #1724: Move/Copy Test Cases to another Test Suite - modern home of
  // the legacy popup gui/templates/dashio/testcases/containerMoveTC.tpl
  // (served by lib/testcases/containerEdit.php: move_testcases_viewer,
  // do_move_tcase_set, do_copy_tcase_set, do_copy_tcase_set_ghost). The
  // legacy controller is now a session-guarded 302 shim to this page, which
  // talks to api/tcmovecopy: every write re-proves mgt_modify_tc on the
  // OWNING test project and that each submitted id is a test case of the
  // addressed source suite, which the legacy GET forms did not do.
  $actions->containerMoveTC = null;
  if ($tproject_id > 0 && !empty($_SESSION['userID'])) {
    $actions->containerMoveTC = "/gui/templates/testcases/containerMoveTC.html?{$ctx}";
  }

  // Add/Remove Test Cases modernized screen (Dashio standalone page) - Refs #593
  if ($tplan_id > 0) {
    $actions->planAddTC = "/gui/templates/plans/planAddTCView.html?{$ctx}";
  } else {
    $actions->planAddTC = null;
  }

  // Test Plan Navigator hub (modernized lib/plan/planTCNavigator.php +
  // lib/plan/planAddTCNavigator.php) - Refs #1572. Legacy frameset features
  // planAddTC/planRemoveTC/planUpdateTC/show_ve/test_urgency/tc_exec_assignment
  // now land here; the hub forwards to the modern plan action screens.
  if ($tplan_id > 0) {
    $actions->planNav = "/gui/templates/plans/planNav.html?{$ctx}";
  } else {
    $actions->planNav = "/gui/templates/plans/planNav.html?testproject_id={$tproject_id}";
  }

  // Test Case Summary viewer (modernized lib/ajax/gettestcasesummary.php) -
  // Refs #1767. The legacy endpoint was the ExtJS tooltip backend of the
  // Add/Remove Test Cases workframe and had NO rights check at all: any
  // authenticated user could read the summary of a test case of ANY test
  // project, and the RichEdit blob was echoed raw into the caller DOM. The
  // modern popup talks to api/tcsummary, which proves the OWNING project by
  // walking nodes_hierarchy and enforces mgt_view_tc on it. tcase_id is
  // appended by the caller because it addresses one test case; the screen is
  // also reachable from the modern Test Case Viewer (one button per version
  // card, gui/templates/testcases/tcView.html openSummaryPopup()). Both
  // callers build the URL themselves because they know the test case id, which
  // this context entry cannot.
  $actions->tcSummary = "/gui/templates/testcases/tcSummary.html?{$ctx}";

  $actions->fullTextSearch = "/gui/templates/search/searchAdvancedView.html?{$ctx}";

  // Full-Text Search one-box screen (modernized lib/search/searchMgmt.php,
  // Refs #1785). The legacy navBar fullTextSearch form POSTs to the
  // searchMgmt.php shim, which redirects here forwarding the target term.
  $actions->searchMgmt = "/gui/templates/search/searchMgmt.html?{$ctx}";

  // MD/XML Test Case Import modernized screen
  $actions->tcImport = "/gui/templates/testcases/tcImport.html?{$ctx}";

  // Create Test Cases from Issue XML (Mantis) modernized screen (Refs #1502)
  $actions->tcCreateFromIssues =
    "/gui/templates/testcases/tcCreateFromIssues.html?{$ctx}";

  // Test Specification Import standalone screen (modernized lib/testcases/
  // tcCreateFromIssue.php, Refs #1896). The legacy controller resolved a
  // template (testcases/tcCreateFromIssue.tpl) that never existed in
  // gui/templates/dashio, so the screen was dead code; it is now a redirect
  // shim to this page.
  $actions->tcCreateFromIssue =
    "/gui/templates/testcases/tcCreateFromIssue.html?{$ctx}";

  // Mantis Issue XML import modernized screen (Refs #1948): full-featured
  // twin of tcCreateFromIssues (#1502) with an in-screen suite picker and
  // duplicate criteria/actions through the verbatim 1.9.20 saveImportedTCData
  // engine; lib/testcases/tcCreateFromIssueMantisXML.php is now a redirect shim.
  $actions->tcCreateFromMantis =
    "/gui/templates/testcases/tcCreateFromMantis.html?{$ctx}";

  $actions->metrics_dashboard =
    "/gui/templates/results/metricsDashboard.html?{$ctx}";

  // Refs #1935: Metrics & Trends dashboard (net-new screen). Aggregates a test
  // plan's current quality snapshot plus a per-build trend (execution status
  // distribution and linked defects) from executions/execution_bugs; 1.9.20
  // shipped only the single-snapshot generalMetrics view, no longitudinal
  // trends. Backed by the api/metricstrends BFF (init/report actions), which
  // enforces testplan_metrics on the owning project. Reachable from the Reports
  // menu (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->metricsTrends =
    "/gui/templates/results/metricsTrends.html?{$ctx}";

  // Refs #1954: Flaky / Unstable Test Cases report (net-new screen). Classifies
  // every test-case version linked to a test plan by the pattern of its
  // execution history (flaky = at least one pass AND one fail, stable =
  // uniform results, unproven = too few executions, not run = never
  // executed); 1.9.20 only ever showed the CURRENT status of a version, so a
  // test case that fails once in a while stayed invisible. Backed by the
  // api/flakytests BFF (init/report/history actions), which enforces
  // testplan_metrics on the owning project. Reachable from the Reports menu
  // (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->flakyTests =
    "/gui/templates/results/flakyTests.html?{$ctx}";

  // Refs #1961: Test Plan Execution History report (net-new screen). Lists
  // every execution row of a test plan (newest first) with build / platform /
  // status / tester filters, per-execution detail and CSV export; 1.9.20
  // exposed the history of a SINGLE test case only, so the plan-wide picture
  // required opening the cases one by one. Backed by the
  // api/exechistoryreport BFF (init/report/detail actions), which enforces
  // testplan_metrics on the owning project. Reachable from the Reports menu
  // (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->execHistoryReport =
    "/gui/templates/results/execHistoryReport.html?{$ctx}";

  // Refs #1957: Test Plan Comparison report (net-new screen). Compares two
  // test plans of the SAME test project side by side (assigned / executed /
  // passed / failed / blocked / not run / pass rate / coverage / defect refs)
  // with the delta (B - A) per metric plus per-build and per-platform
  // breakdowns; 1.9.20 exposed only single-plan reports, so comparing two
  // plans meant reading two report tabs by eye. Backed by the
  // api/plancomparison BFF (projects/init/report actions), which enforces
  // testplan_metrics on the owning project of both plans. Reachable from the
  // Reports menu (cfg/reports.cfg.php entry + api/aside mapping) and via this
  // action.
  $actions->planComparison =
    "/gui/templates/results/planComparison.html?{$ctx}";

  // Refs #1962: Test Plan Build Comparison report (net-new screen). Compares
  // the SAME test plan across two builds at the individual test-case version
  // level (fixed / regressed / new pass / new fail / unchanged), because
  // 1.9.20 shows only the current status and the existing 2.0.1 reports either
  // compare two plans or only aggregate a per-build trend. Backed by the
  // api/buildcomparison BFF (init/report actions), which enforces
  // testplan_metrics on the owning project. Reachable from the Reports menu
  // (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->buildComparison =
    "/gui/templates/results/buildComparison.html?{$ctx}";

  // Refs #1963: Test Plan Platform Comparison report (net-new screen). The
  // SAME test plan across two of its platforms at the individual test-case
  // version level (fixed / regressed / new pass / new fail / unchanged),
  // because 1.9.20 only repeats the current status per platform. Backed by the
  // api/platformcomparison BFF (init/report actions), which enforces
  // testplan_metrics on the owning project. Reachable from the Reports menu
  // (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->platformComparison =
    "/gui/templates/results/platformComparison.html?{$ctx}";

  // Refs #1973: Test Plan Execution Burn-down report (net-new screen). Every
  // 1.9.20 report is a point-in-time snapshot; the only time axis was the
  // per-build strip of metricsTrends. This screen plots the distinct executed
  // (test-case version, platform) assignments against the remaining-to-run
  // over the last N days, optionally scoped to one build. Backed by the
  // api/execburndown BFF (init/report actions), which enforces
  // testplan_metrics on the owning project. Reachable from the Reports menu
  // (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->execBurnDown =
    "/gui/templates/results/execBurnDown.html?{$ctx}";

  // Refs #1975 / #1073: Test Execution Duration & Throughput report (net-new
  // screen). TestLink 1.9.20 stores the actual duration of every execution
  // (executions.execution_duration, minutes) but no screen reports it: the
  // history of a test case shows one run at a time and every report aggregates
  // STATUS only. This report aggregates the recorded durations (avg / median /
  // p90 / min / max / total), the per-day throughput and the slowest versions
  // over a rolling window. Backed by the api/execduration BFF (init/report
  // actions), which enforces testplan_metrics on the owning project.
  // Reachable from the Reports menu (cfg/reports.cfg.php entry + api/aside
  // mapping) and via this action.
  $actions->execDuration =
    "/gui/templates/results/execDuration.html?{$ctx}";

  // Refs #1976: Test Plan Attachment Inventory report (net-new screen). 1.9.20
  // only lists the attachments of one object at a time; this screen aggregates
  // every file carried by the plan, its linked test cases, their versions and
  // steps, and its executions (size, MIME type, upload date, download link).
  // Backed by the api/attachmentinventory BFF (action init), which enforces
  // testplan_metrics on the owning project+plan. Reachable from the Reports
  // menu (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->attachmentInventory =
    "/gui/templates/results/attachmentInventory.html?{$ctx}";

  // Refs #1977: Test Plan Tester Workload report (net-new screen). 1.9.20
  // shows assignments one test case at a time and has no per-tester view of
  // the plan; this report aggregates, per tester, the assignments (any build),
  // the executed ones, the remaining/overdue ones and the execution results
  // (passed/failed/blocked, pass rate), plus summary KPIs. Backed by the
  // api/testerworkload BFF (init/report actions), which enforces
  // testplan_metrics on the owning project. Reachable from the Reports menu
  // (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->testerWorkload =
    "/gui/templates/results/testerWorkload.html?{$ctx}";

  // Refs #1978: Test Plan Priority Coverage report (net-new screen). 1.9.20
  // reports execution status per build / suite / tester / keyword but never per
  // test case IMPORTANCE, so a lead cannot see whether the High priority scope
  // is executed and green. This report aggregates every version assigned to the
  // plan per importance band (total / executed / passed / failed / blocked /
  // not run / coverage / pass rate) plus the latest execution detail, and
  // issues a ready / at_risk / watch verdict. Backed by the api/prioritycoverage
  // BFF (init/report actions), which enforces testplan_metrics on the owning
  // project. Reachable from the Reports menu (cfg/reports.cfg.php entry +
  // api/aside mapping) and via this action.
  $actions->priorityCoverage =
    "/gui/templates/results/priorityCoverage.html?{$ctx}";

  // Refs #1979: Test Plan Failure Pareto report (net-new screen). Ranks the
  // test cases of the plan by number of failed executions and shows which few
  // of them concentrate 80% of the failures (clean / concentrated / diffuse
  // verdict). Backed by the api/failurepareto BFF (init/report), reachable from
  // the Reports menu (cfg/reports.cfg.php + api/aside mapping) and this action.
  $actions->failurePareto =
    "/gui/templates/results/failurePareto.html?{$ctx}";

  // Refs #2161: Test Plan Execution Data Quality report (net-new screen). Audits
  // the plan execution history for integrity anomalies (unassigned versions,
  // orphan builds/platforms, unknown testers, invalid status, future
  // timestamps) and issues a clean / watch / at_risk verdict. Backed by the
  // api/executiondataquality BFF (init/report), reachable from the Reports menu
  // (cfg/reports.cfg.php + api/aside mapping) and this action.
  $actions->executionDataQuality =
    "/gui/templates/results/executionDataQuality.html?{$ctx}";

  // Refs #1980: Test Plan Results by Build report (net-new screen). One row
  // per build of the plan with the latest execution status of every assigned
  // version (passed / failed / blocked / not run), pass rate, coverage and the
  // execution-event count. Backed by api/resultsbybuild (init/report),
  // reachable from the Reports menu (cfg/reports.cfg.php + api/aside mapping)
  // and this action.
  $actions->resultsByBuild =
    "/gui/templates/results/resultsByBuild.html?{$ctx}";

  // Refs #1981: Test Plan Blocked Tests Ageing report (net-new screen). Lists
  // the test cases of the plan whose latest execution is blocked, with the
  // whole-day age since that execution, the blocking note, the tester and the
  // linked defects; KPIs + clear/watch/at-risk verdict. Backed by the
  // api/blockedageing BFF (init/report), reachable from the Reports menu
  // (cfg/reports.cfg.php + api/aside mapping) and this action.
  $actions->blockedAgeing =
    "/gui/templates/results/blockedAgeing.html?{$ctx}";

  // Refs #1989: Test Plan Execution Ageing report (net-new screen). Answers
  // "which test cases assigned to this plan have not been run for a long
  // time?" - 1.9.20 has no freshness dimension. Ages every assigned
  // (tcversion, platform) unit from its latest execution in the plan,
  // buckets it (fresh/aging/stale/dormant/never) and rolls the buckets up
  // per test suite. Backed by the api/executionageing BFF (init/report),
  // reachable from the Reports menu (cfg/reports.cfg.php + api/aside
  // mapping) and this action.
  $actions->executionAgeing =
    "/gui/templates/results/executionAgeing.html?{$ctx}";

  // Refs #2162: Test Plan Failure Retest Lag report (net-new screen). Measures
  // how long each failed assigned (tcversion, platform) unit waits for a
  // passing retest: retested lag or open-failure age, bucketed recent / watch /
  // overdue with a per-suite roll-up. Backed by the api/retestlag BFF
  // (init/report), reachable from the Reports menu and this action.
  $actions->retestLag =
    "/gui/templates/results/retestLag.html?{$ctx}";

  // Refs #2163: Test Plan First Execution Latency report (net-new screen).
  // Measures how long each assigned (tcversion, platform) unit waits for its
  // first execution, bucketed same day / within a week / within a month /
  // over a month / never, with a per-suite roll-up. Backed by the
  // api/firstexecutionlatency BFF (init/report), reachable from the Reports
  // menu and this action.
  $actions->firstExecutionLatency =
    "/gui/templates/results/firstExecutionLatency.html?{$ctx}";

  // Refs #2005: Test Plan Execution Timeline report (net-new screen).
  // Chronological plan-wide activity: daily executions and results, testers,
  // first runs and cumulative coverage. Backed by api/executiontimeline.
  $actions->executionTimeline =
    "/gui/templates/results/executionTimeline.html?{$ctx}";

  // Refs #2007: Test Plan Unassigned Tests report (net-new screen).
  // Assigned test-case versions with no active tester, with build/platform
  // re-scoping and CSV. Backed by the api/unassignedtests BFF (init/report).
  $actions->unassignedTests =
    "/gui/templates/results/unassignedTests.html?{$ctx}";

  $actions->executionOwnership =
    "/gui/templates/results/executionOwnership.html?{$ctx}";

  $actions->executionBottleneck =
    "/gui/templates/results/executionBottleneck.html?{$ctx}";

  // Refs #2011: Test Plan Linked Defects report (net-new screen).
  // Defects linked to this plan's executions, grouped by defect with
  // build/platform/result re-scoping. Backed by api/linkeddefects.
  $actions->linkedDefects =
    "/gui/templates/results/linkedDefects.html?{$ctx}";

  // Refs #2012: Test Plan Step Coverage report (net-new screen).
  // Design-step completeness of the plan's assigned test-case versions.
  $actions->stepCoverage =
    "/gui/templates/results/stepCoverage.html?{$ctx}";

  // Refs #2018: Test Plan Defect Density report (net-new screen).
  // Distinct linked defects per failed run of the plan's assigned versions.
  $actions->defectDensity =
    "/gui/templates/results/defectDensity.html?{$ctx}";

  // Refs #2021: Defect Severity Distribution report (net-new screen).
  // Classified execution defects per test plan, with triage metadata.
  $actions->defectSeverity =
    "/gui/templates/results/defectSeverity.html?{$ctx}";

  // Refs #2024: Step Execution Results report (net-new screen).
  // Per-step pass/fail/blocked evidence from execution_tcsteps.
  $actions->stepExecutionResults =
    "/gui/templates/results/stepExecutionResults.html?{$ctx}";

  // Refs #2042: Step Failure Hotspots report (net-new screen).
  // Failed/blocked design-step evidence from execution_tcsteps.
  $actions->stepFailureHotspots =
    "/gui/templates/results/stepFailureHotspots.html?{$ctx}";

  // Refs #2044: Defect Verification Gap report (net-new screen).
  // Linked defects with missing, later or contradictory execution evidence.
  $actions->defectVerification =
    "/gui/templates/results/defectVerification.html?{$ctx}";
  $actions->defectClosureLag =
    "/gui/templates/results/defectClosureLag.html?{$ctx}";

  // Refs #2047: Requirement Traceability Gaps (net-new screen).
  // Open, stale and closed requirement-to-test-case links.
  $actions->reqTraceabilityGaps =
    "/gui/templates/results/reqTraceabilityGaps.html?{$ctx}";

  // Refs #2014: Test Plan Execution Notes Coverage report (net-new screen).
  // Which assigned test-case versions carry explanatory execution evidence.
  $actions->execNotesCoverage =
    "/gui/templates/results/execNotesCoverage.html?{$ctx}";

  // Refs #2031: Defect Arrival Rate report (net-new screen).
  // First appearance of distinct defects linked to plan executions.
  $actions->defectArrivalRate =
    "/gui/templates/results/defectArrivalRate.html?{$ctx}";

  // Refs #2036: Execution Flakiness report (net-new screen).
  // Status changes across a plan's assigned test-case versions.
  $actions->executionFlakiness =
    "/gui/templates/results/executionFlakiness.html?{$ctx}";

  // Refs #2139: Execution Result Streak report (net-new screen).
  // Consecutive same-result runs of each assigned test-case version.
  $actions->resultStreak =
    "/gui/templates/results/resultStreak.html?{$ctx}";

  // Refs #2144: Execution Heatmap report (net-new screen).
  // Day-of-week x hour distribution of the plan's executions.
  $actions->executionHeatmap =
    "/gui/templates/results/executionHeatmap.html?{$ctx}";

  // Refs #2149: Suite x Tester Execution Matrix report (net-new screen).
  // Suites as rows, assigned testers as columns, execution coverage per cell.
  $actions->suiteTesterMatrix =
    "/gui/templates/results/suiteTesterMatrix.html?{$ctx}";

  // Refs #2152: Cross-Tester Result Consistency (net-new report).
  // Each tester's latest result per assigned test case; divergent /
  // consistent / single-tester / never-run verdicts.
  $actions->testerConsistency =
    "/gui/templates/results/testerConsistency.html?{$ctx}";

  // Refs #2156: Test Plan Never-Passed Tests (net-new report).
  // Assigned rows that never produced a passing execution: never run,
  // failed only, blocked only or mixed without a pass.
  $actions->neverPassed =
    "/gui/templates/results/neverPassed.html?{$ctx}";

  // Refs #2158: Test Plan Tester Execution Throughput (net-new report).
  // Per-tester execution output over time - first runs, re-runs, results
  // and active days.
  $actions->testerThroughput =
    "/gui/templates/results/testerThroughput.html?{$ctx}";

  // Refs #2174: Test Plan Tester Diversity (net-new report).
  // Distinct testers who executed each assigned test of one plan.
  $actions->testerDiversity =
    "/gui/templates/results/testerDiversity.html?{$ctx}";

  // Refs #2177: Test Plan Design Version Drift (net-new report).
  // Assigned design version vs the latest version of each test case.
  $actions->versionDrift =
    "/gui/templates/results/versionDrift.html?{$ctx}";

  // Refs #2182: Test Plan Build Freshness (net-new report).
  // Build age vs the last execution evidence recorded for one plan.
  $actions->buildFreshness =
    "/gui/templates/results/buildFreshness.html?{$ctx}";

  // Refs #2179: Test Plan Defect Linkage Gap (net-new report).
  // Failed and blocked runs that carry no linked defect.
  $actions->defectLinkageGap =
    "/gui/templates/results/defectLinkageGap.html?{$ctx}";
  $actions->reqLinkFreshness =
    "/gui/templates/results/reqLinkFreshness.html?{$ctx}";

  // Refs #2159: Test Plan Execution Result Transition Matrix (net-new).
  // Which previous result leads to which next result across the consecutive
  // executions of each assigned test-case version.
  $actions->resultTransitions =
    "/gui/templates/results/resultTransitions.html?{$ctx}";

  // Refs #2160: Test Plan Execution Duration Distribution (net-new).
  // How long the plan's executions actually take, bucketed by recorded
  // execution minutes.
  $actions->durationDistribution =
    "/gui/templates/results/durationDistribution.html?{$ctx}";

  // Refs #2191: Test Plan Assignment Churn (net-new report).
  // Tester ownership changes across the assigned units of one test plan.
  $actions->assignmentChurn =
    "/gui/templates/results/assignmentChurn.html?{$ctx}";

  $actions->keywordUsage =
    "/gui/templates/results/keywordUsage.html?{$ctx}";

  // Refs #1983: Test Plan Completion Forecast report (net-new screen).
  // Answers the manager question 1.9.20 never could - will this plan
  // finish by its milestone deadline? Execution velocity over a trailing
  // window, projected completion date (ETA) of the remaining work and a
  // per-milestone on_track / at_risk / late / stalled verdict. Backed by
  // the api/planforecast BFF (init/report), reachable from the Reports
  // menu (cfg/reports.cfg.php + api/aside mapping) and this action.
  $actions->planForecast =
    "/gui/templates/results/planForecast.html?{$ctx}";

  $actions->milestoneDelivery =
    "/gui/templates/results/milestoneDelivery.html?{$ctx}";

  // Refs #2087: Test Plan Build Release Readiness (net-new report).
  $actions->buildReleaseReadiness =
    "/gui/templates/results/buildReleaseReadiness.html?{$ctx}";

  // Refs #2095: Test Plan Assignment Ageing (net-new report).
  $actions->assignmentAgeing =
    "/gui/templates/results/assignmentAgeing.html?{$ctx}";

  // Refs #2097: Test Plan Cross-Platform Result Divergence (net-new report).
  $actions->platformDivergence =
    "/gui/templates/results/platformDivergence.html?{$ctx}";

  // Refs #2099: Test Case Keyword Coverage (net-new project report).
  $actions->tcKeywordCoverage =
    "/gui/templates/results/tcKeywordCoverage.html?{$ctx}";

  // Refs #1984: Test Plan Estimated vs Actual Execution Effort report
  // (net-new screen). TestLink stores the per-version estimate and the actual
  // run duration but no screen ever compares them; this answers "which
  // tests/suites run over budget, and how far off was the estimate?".
  // Backed by the api/execeffort BFF (init/report), reachable from the
  // Reports menu (cfg/reports.cfg.php + api/aside mapping) and this action.
  $actions->execEffort =
    "/gui/templates/results/execEffort.html?{$ctx}";

  // Refs #1986: Test Plan Test Case Version Churn report (net-new screen).
  // tcversions keeps every design revision and testplan_tcversions pins some
  // of them, but no 1.9.20/2.0.1 screen reports rework history or outdated
  // pins; this exposes both. Backed by the api/versionchurn BFF (init/report),
  // reachable from the Reports menu (cfg/reports.cfg.php + api/aside mapping)
  // and this action.
  $actions->versionChurn =
    "/gui/templates/results/versionChurn.html?{$ctx}";

  // Refs #1987: Test Plan Build x Platform Coverage Matrix report (net-new
  // screen). Cross-tabulates every build of a plan against every platform of
  // the plan with assigned / executed / passed / failed / blocked / not-run,
  // coverage and pass rate per cell, plus per-build and per-platform totals;
  // 1.9.20 only ever reports one build or one platform at a time. Backed by
  // the api/buildplatformmatrix BFF (init/report), reachable from the Reports
  // menu (cfg/reports.cfg.php + api/aside mapping) and this action.
  $actions->buildPlatformMatrix =
    "/gui/templates/results/buildPlatformMatrix.html?{$ctx}";

  // Refs #1988: Test Plan Execution Frequency / re-run analysis report
  // (net-new screen). Shows, per assigned test case of the plan, how often it
  // was executed, how many re-runs that means, who ran it, on which builds and
  // the resulting under/over-tested verdict; 1.9.20 only ever reports the
  // latest status of a test case, never its execution frequency. Backed by the
  // api/execfrequency BFF (init/report), reachable from the Reports menu
  // (cfg/reports.cfg.php + api/aside mapping) and this action.
  $actions->execFrequency =
    "/gui/templates/results/execFrequency.html?{$ctx}";

  // Refs #1990: Test Plan Portfolio Summary (net-new cross-plan report).
  // 1.9.20 lists plans only as management records and every metrics report
  // reads ONE plan, so the execution health of the whole project has no view.
  $actions->planPortfolio =
    "/gui/templates/results/planPortfolio.html?{$ctx}";

  // Refs #1994: Test Plan Custom Fields Coverage (net-new cross-plan report).
  // tplanWithCF shows the design custom-field values of ONE plan; this screen
  // answers whether those fields are being filled across every plan.
  $actions->tplanCfCoverage =
    "/gui/templates/results/tplanCfCoverage.html?{$ctx}";

  $actions->tpwcGaps =
    "/gui/templates/results/tpwcGaps.html?{$ctx}";

  // Refs #1995: Test Plan Keyword Coverage (net-new per-keyword report).
  // keywordBarChart charts status counts only; this screen adds coverage,
  // pass rate, keyword gaps and untagged assigned versions.
  $actions->keywordCoverage =
    "/gui/templates/results/keywordCoverage.html?{$ctx}";

  // Refs #1991: Test Plan Build Quality Trend (net-new chronological report).
  // resultsByBuild shows a per-build snapshot and buildComparison diffs exactly
  // two builds; neither answers "is the plan getting better or worse?".
  $actions->buildTrend =
    "/gui/templates/results/buildTrend.html?{$ctx}";

  // Refs #2056: Build Execution Activity (net-new per-build activity report).
  // buildTrend shows the latest-status snapshot; this report groups all
  // execution events of the plan by build (result mix, testers, duration).
  $actions->buildActivity =
    "/gui/templates/results/buildActivity.html?{$ctx}";

  // Refs #1992: Test Plan Platform Coverage Matrix (net-new cross-platform
  // report). platformComparison diffs two platforms and resultsByBuild shows
  // per-build snapshots; neither answers "which assigned test cases pass on
  // EVERY platform?". Platforms are columns, assigned versions are rows.
  $actions->platformMatrix =
    "/gui/templates/results/platformMatrix.html?{$ctx}";

  // Refs #1993: Test Plan Suite x Build Coverage Matrix (net-new report).
  // resultsByBuild reports a whole plan on one build and resultsByTSuite one
  // suite on one build; neither answers "which suite is green in which build?".
  // Suites are rows, builds are columns, each cell carries coverage/results.
  // Backed by the api/suitebuildmatrix BFF (init/report), reachable from the
  // Reports menu (cfg/reports.cfg.php + api/aside mapping) and this action.
  $actions->suiteBuildMatrix =
    "/gui/templates/results/suiteBuildMatrix.html?{$ctx}";

  // Refs #1999: Test Plan Test Case x Build Result Matrix (net-new report).
  // resultsByBuild reports a whole plan on one build and suiteBuildMatrix
  // groups by suite; neither shows each individual test case against every
  // build. Test-case versions are rows, builds are columns, each cell carries
  // the latest execution result. Backed by the api/tcbuildmatrix BFF.
  $actions->tcBuildMatrix =
    "/gui/templates/results/tcBuildMatrix.html?{$ctx}";

  // Refs #1997: Test Plan Tester x Build Execution Matrix (net-new report).
  // testerWorkload answers "who is overloaded?" and suiteBuildMatrix "which
  // suite is green in which build?"; this adds the tester/build cross-tab.
  // Backed by the api/testerbuildmatrix BFF (init/report).
  $actions->testerBuildMatrix =
    "/gui/templates/results/testerBuildMatrix.html?{$ctx}";
  // Refs #2136: Test Plan Tester x Platform Execution Matrix.
  $actions->testerPlatformMatrix =
    "/gui/templates/results/testerPlatformMatrix.html?{$ctx}";

  // Refs #1996: Test Plan Suite x Platform Coverage Matrix (net-new report).
  // suiteBuildMatrix answers "which suite is green in which build?" and
  // platformMatrix "which test case is green on which platform?"; this report
  // completes the triangle with suites as rows and platforms as columns.
  // Backed by the api/suiteplatformmatrix BFF (init/report).
  $actions->suitePlatformMatrix =
    "/gui/templates/results/suitePlatformMatrix.html?{$ctx}";

  // Refs #1956: Test Specification Health report (net-new screen). Shows, per
  // TEST CASE of a test project, the health checks it fails (duplicate name,
  // empty summary, no linked requirement, never executed, stale); 1.9.20 only
  // ever asked "does this name already exist?" for the single case being
  // created (lib/testcases/nameCheck.php) and never showed the project-wide
  // picture. Backed by the api/tcspechealth BFF (init/report/case actions),
  // which enforces mgt_view_tc on the addressed test project. Reachable from
  // the Test Specification section of the ASIDE menu (api/aside/index.php) and
  // via this action.
  $actions->tcSpecHealth =
    "/gui/templates/testcases/tcSpecHealth.html?{$ctx}";

  // Refs #2092: Test Specification Complexity Profile (net-new project
  // report). Backed by api/speccomplexity, which enforces mgt_view_tc on the
  // addressed project before resolving it.
  $actions->specComplexity =
    "/gui/templates/testcases/specComplexity.html?{$ctx}";

  // Refs #2164: Test Suite Structure Profile (net-new read-only project
  // report). Backed by api/suitestructure, which enforces mgt_view_tc on the
  // addressed project before resolving it.
  $actions->suiteStructure =
    "/gui/templates/testcases/suiteStructure.html?{$ctx}";

  // Refs #2165: Test Specification Design Churn (net-new read-only project
  // report). Backed by api/specchurn, which enforces mgt_view_tc on the
  // addressed project before resolving it.
  $actions->specChurn =
    "/gui/templates/testcases/specChurn.html?{$ctx}";
  $actions->archiveData =
    "/gui/templates/testcases/archiveData.html?{$ctx}";

  // Refs #2166: Test Specification Integrity Audit (net-new read-only project
  // report). Surfaces duplicate external ids, duplicate sibling names, missing
  // external ids, empty cases and cases without steps - an integrity check the
  // legacy Duplicate Name Check (lib/testcases/nameCheck.php) only answered for
  // a single case at creation time. Backed by api/specintegrity, which enforces
  // mgt_view_tc on the addressed project before resolving it.
  $actions->specIntegrity =
    "/gui/templates/testcases/specIntegrity.html?{$ctx}";

  // Refs #2167: Test Case Reuse Inventory (net-new read-only project report).
  // Answers which test cases are actually reused across test plans and which
  // are dead design. Backed by api/tcreuseaudit, which enforces mgt_view_tc on
  // the addressed project before resolving it.
  $actions->tcReuseAudit =
    "/gui/templates/testcases/tcReuseAudit.html?{$ctx}";

  // Refs #2168: Test Case Requirement Coverage (net-new read-only project
  // report). Shows which test cases are traced to requirements on their latest
  // design version, which only keep stale links on older versions, and which
  // are entirely uncovered. Backed by api/tcreqcoverage, which enforces
  // mgt_view_tc on the addressed project before resolving it.
  $actions->tcReqCoverage =
    "/gui/templates/testcases/tcReqCoverage.html?{$ctx}";

  // Refs #2169: Test Case Design Profile (net-new read-only project report).
  // Summarizes the priority, automation (manual vs automated) and
  // execution-time (estimate) shape of the specification, per case and rolled
  // up by suite, with a per-case version drill-down. Backed by
  // api/tcdesignprofile, which enforces mgt_view_tc on the addressed project
  // before resolving it.
  $actions->tcDesignProfile =
    "/gui/templates/testcases/tcDesignProfile.html?{$ctx}";

  // Refs #2195: Test Case Authorship Concentration (net-new read-only project
  // report). Groups the latest design version of each test case by its author,
  // measuring top-author share, bus factor, handovers and shared authorship.
  // Backed by api/tcauthorship, which enforces mgt_view_tc on the addressed
  // project before resolving it.
  $actions->tcAuthorship =
    "/gui/templates/testcases/tcAuthorship.html?{$ctx}";

  // Refs #2197: Test Case Step Readiness (net-new read-only project report).
  // Profiles active steps of each test case's latest design version for action,
  // expected-result and numbering completeness. Backed by api/tcstepreadiness,
  // which enforces mgt_view_tc on the addressed project before resolving it.
  $actions->tcStepReadiness =
    "/gui/templates/testcases/tcStepReadiness.html?{$ctx}";

  // Refs #2198: Test Case Custom Field Completeness (net-new read-only project
  // report). Profiles active design custom fields on each test case's latest
  // design version. Backed by api/tccustomfieldcoverage, which enforces
  // mgt_view_tc on the addressed project before resolving it.
  $actions->tcCustomFieldCoverage =
    "/gui/templates/testcases/tcCustomFieldCoverage.html?{$ctx}";

  // Refs #2199: Test Case Execution Evidence Coverage (net-new read-only project
  // report). Aggregates execution evidence across every test plan of the project
  // for each test case's latest design version. Backed by api/tcexecutionevidence,
  // which enforces mgt_view_tc on the addressed project before resolving it.
  $actions->tcExecutionEvidence =
    "/gui/templates/testcases/tcExecutionEvidence.html?{$ctx}";
  // Refs #2201: Test Case Cross-Plan Result Divergence (net-new read-only
  // project report). Compares the latest design version's execution result
  // across every test plan of the project. Backed by api/tcplandivergence,
  // which enforces mgt_view_tc on the addressed project before resolution.
  $actions->tcPlanDivergence =
    "/gui/templates/testcases/tcPlanDivergence.html?{$ctx}";
  // Refs #2202: Test Case Keyword Tagging Drift (net-new read-only project
  // report). Reconstructs keyword tag sets for every design version and
  // detects lost/added tags after redesign. Backed by api/tckeyworddrift,
  // which enforces mgt_view_tc on the addressed project before resolution.
  $actions->tcKeywordDrift =
    "/gui/templates/testcases/tcKeywordDrift.html?{$ctx}";
  // Refs #2203: Test Case Step Continuity Drift (net-new read-only project
  // report). Reconstructs active steps of every design version and detects
  // lost steps / changed expected results after redesign. Backed by
  // api/tcstepdrift, which enforces mgt_view_tc on the addressed project.
  $actions->tcStepDrift =
    "/gui/templates/testcases/tcStepDrift.html?{$ctx}";
  // Refs #2205: Test Case Custom Field Value Drift (net-new read-only project
  // report). Reconstructs active design custom-field values of every design
  // version and detects lost/changed/added values after redesign. Backed by
  // api/tccustomfielddrift, which enforces mgt_view_tc on the addressed project.
  $actions->tcCustomFieldDrift =
    "/gui/templates/testcases/tcCustomFieldDrift.html?{$ctx}";
  // Refs #2206: Test Case Narrative Drift (net-new read-only project
  // report). Reconstructs summary and preconditions of every design version
  // and detects lost/changed/added narrative after redesign. Backed by
  // api/tctextdrift, which enforces mgt_view_tc on the addressed project.
  $actions->tcTextDrift =
    "/gui/templates/testcases/tcTextDrift.html?{$ctx}";
  // Refs #2207: Test Case Requirement Link Drift (net-new read-only project
  // report). Reconstructs active requirement links of every design version
  // and detects lost/added links after redesign. Backed by api/tcreqdrift,
  // which enforces mgt_view_tc on the addressed project.
  $actions->tcReqDrift =
    "/gui/templates/testcases/tcReqDrift.html?{$ctx}";
  // Refs #2208: Test Case Design Attribute Drift (net-new read-only project
  // report). Compares importance, urgency and execution type of the latest
  // design version against earlier design versions. Backed by
  // api/tcattributedrift, which enforces mgt_view_tc on the addressed project.
  $actions->tcAttributeDrift =
    "/gui/templates/testcases/tcAttributeDrift.html?{$ctx}";
  // Refs #2209: Test Case Execution Estimate Drift (net-new read-only project
  // report). Compares estimated_exec_duration of the latest design version
  // against earlier design versions (growth, cuts, fluctuations, removed
  // estimates). Backed by api/tcestimatedrift, which enforces mgt_view_tc on
  // the addressed project before resolution.
  $actions->tcEstimateDrift =
    "/gui/templates/testcases/tcEstimateDrift.html?{$ctx}";
  // Refs #2213: Test Case Lifecycle Status Drift (net-new read-only project
  // report). Compares latest design version status / is_open against earlier
  // design versions across every test case of the addressed project. Backed by
  // api/tcstatusdrift, which enforces mgt_view_tc on the addressed project
  // before resolution.
  $actions->tcStatusDrift =
    "/gui/templates/testcases/tcStatusDrift.html?{$ctx}";
  // Refs #2216: Test Case Step Text Drift (net-new read-only project report).
  // Compares the latest design version's active step actions / expected results
  // against earlier design versions across every test case of the project.
  // Backed by api/tcsteptextdrift, which enforces mgt_view_tc on the addressed
  // project before resolution.
  $actions->tcStepTextDrift =
    "/gui/templates/testcases/tcStepTextDrift.html?{$ctx}";
  // Refs #2221: Requirement Coverage Drift (net-new read-only project report).
  // Compares active requirement-to-test-case links against archived revisions
  // across every requirement of the addressed project. Backed by
  // api/reqcoveragedrift, which enforces mgt_view_req on the addressed project
  // before resolution.
  $actions->reqCoverageDrift =
    "/gui/templates/requirements/reqCoverageDrift.html?{$ctx}";
  // Refs #2222: Requirement Revision Churn (net-new read-only project report).
  // Profiles design versions and archived revision snapshots across every
  // requirement of the addressed project. Backed by api/reqrevisionchurn,
  // which enforces mgt_view_req on the addressed project before resolution.
  $actions->reqRevisionChurn =
    "/gui/templates/requirements/reqRevisionChurn.html?{$ctx}";

  // Refs #1568: Metrics & Reports launcher hub (legacy lib/results/resultsNavigator.php)
  $actions->resultsNav = "/gui/templates/results/resultsNavigator.html?{$ctx}";

  // Refs #1063: Performance Test Reports / JMeter JTL Viewer (net-new screen;
  // 1.9.20 shipped no JMeter/JTL viewer and the schema has no performance
  // result tables). Project-scoped and STATELESS: the screen uploads a JTL
  // result log (CSV or XML) to api/perfreports, which parses it in a streaming
  // fashion and answers a summary + per-label report; testplan_metrics is
  // enforced on the addressed test project. Reachable from the Reports menu
  // (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->perfReports = "/gui/templates/results/perfReports.html?{$ctx}";

  // Refs #2145: JMeter JTL Viewer with saved runs. Persistent companion to the
  // stateless Performance Test Reports screen: uploads are stored per test
  // project and can be reopened/deleted through api/jmeterjtl.
  $actions->jmeterJtlViewer =
    "/gui/templates/results/jmeterJtlViewer.html?{$ctx}";

  // Refs #1062: Automation Test Reports (net-new screen). Aggregates a test
  // plan's automated vs manual execution by automation type, per build, from
  // the linked tcversions/executions (1.9.20 shipped no automation-reporting
  // screen). Backed by the api/automationreports BFF, which enforces
  // testplan_metrics on the owning project. Reachable from the Reports menu
  // (cfg/reports.cfg.php entry + api/aside mapping) and via this action.
  $actions->automationReports =
    "/gui/templates/results/automationReports.html?{$ctx}";

  // Refs #1717: Test Cases not run on any Platform (tcNotRunAnyPlatform)
  // modernized. Refs #1718: the legacy controller
  // (lib/results/tcNotRunAnyPlatform.php, which required the removed
  // results.class.php and then called getMapOfLastResult() on a null
  // object) and its two Smarty templates are DELETED, so this action is
  // now the only way to reach the report. The modern screen reads the
  // BFF action not_run_any_platform, which rebuilds the same report from
  // tlTestPlanMetrics::getNeverRunByPlatform() and enforces
  // testplan_metrics server-side.
  $actions->tcNotRunAnyPlatform =
    "/gui/templates/results/tcNotRunAnyPlatform.html?{$ctx}";

  // Refs #1065: Requirements Traceability Matrix report (enhancement
  // screen). Backed by the api/rtm BFF (matrix/context actions, session
  // auth + bffSameOriginGuard, testplan_metrics on the owning project).
  // Also reachable from the Metrics & Reports hub + Reports ASIDE entry via
  // the reports_list entry requirements_traceability_matrix.
  $actions->rtm =
    "/gui/templates/results/rtm.html?{$ctx}";

  // Refs #1965 (roadmap #1065): Requirement Spec Coverage Summary report -
  // the per-spec (module / feature / requirement group) rollup of the RTM
  // coverage semantics. Backed by the api/reqspeccoverage BFF (report/context
  // actions, testplan_metrics on the owning project) and registered in
  // reports_list as req_spec_coverage so the Reports ASIDE + hub expose it.
  $actions->reqSpecCoverage =
    "/gui/templates/results/reqSpecCoverage.html?{$ctx}";

  // Refs #1964: Baseline snapshot creation (gap #1189). The 1.9.20 save was a
  // GET side effect of the Results-by-Test-Suite report and had no modern
  // write path; api/baselinesave owns the insert into
  // baseline_l1l2_context/details behind testplan_metrics.
  $actions->baselineSave =
    "/gui/templates/results/baselineSave.html?{$ctx}";


  $pp = $bb . '/plan';
  // Test Plan Management modernized screen (Dashio standalone page) - Refs #576
  $actions->planView = "/gui/templates/plans/planView.html?{$ctx}";
  // Test Plan Create/Edit modernized screen (Dashio standalone page) - Refs #1882.
  // Replaces the legacy plan/planEdit.php renderer. The screen is
  // PROJECT-scoped (create works with tplan_id=0, the owning project comes
  // from tproject_id), so it lives OUTSIDE the tplan_id guard below; the BFF
  // (api/planedit) re-checks the legacy right mgt_testplan_create on every
  // route and resolves/validates the project there.
  $actions->planEdit = "/gui/templates/plans/planEdit.html?{$ctx}";

  $actions->buildView = null;
  // Project Build Inventory modernized screen (Dashio standalone page) - Refs #2061
  // (project-scoped report, works with tplan_id=0; the BFF re-checks
  // testplan_metrics on every route). Kept OUTSIDE the tplan_id guard below.
  $actions->buildInventory = null;
  $actions->mileView = null;
  $actions->platformAssign = null;
  $actions->milestonesView = null;
  $actions->testcase_assignments = null;

  // testcase_assignments switched to the modernized HTML screen (Refs #660);
  // the BFF (api/tcassignments) enforces the legacy menu right
  // (exec_testcases_assigned_to_me) server-side on every route. Legacy shows
  // this entry whenever the right exists (screen works across ALL plans with
  // no active plan selected), so it stays OUTSIDE the tplan_id guard below.
  if (!empty($_SESSION['userID'])) {
    $actions->testcase_assignments =
      "/gui/templates/execute/tcAssignments.html?{$ctx}";
  }

  // Builds & Releases modernized screen (Dashio standalone page) - Refs #1030
  // (moved to the Projects aside scope; builds are project-scoped entities —
  // builds.testproject_id, no testplan_id — so the URL is valid with NO test
  // plan selected (tplan_id=0), decoupling menu presence from countPlans).
  //
  // The ctx carries tplan_id unconditionally (assigned at 1844), so a
  // tplan_id=0 URL is what opens a project-wide builds list; the BFF
  // (api/builds) still enforces the project-scoped right server-side on
  // every route (Refs #503).
  $actions->buildView = "/gui/templates/plans/buildsView.html?{$ctx}";
  $actions->buildNew = "/gui/templates/plans/buildsView.html?{$ctx}";
  $actions->buildInventory =
    "/gui/templates/plans/buildInventory.html?{$ctx}";

  if ($tplan_id >0) {
    // Build Create/Edit modernized screen (Dashio standalone page) - Refs #1787.
    // Replaces the legacy plan/buildEdit.php renderer (legacy controller +
    // dashio templates deleted in Refs #1125). The screen is
    // plan-scoped (the build's owning project is resolved through the plan),
    // so it lives inside the tplan_id guard. The BFF (api/builds) re-checks
    // the legacy right testplan_create_build on every route and additionally
    // resolves the project through the test plan, so a forged tplan_id from
    // another project can never reach another project's builds or design
    // custom fields.
    $actions->buildEdit = "/gui/templates/plans/buildEdit.html?{$ctx}";
    // Assign Platforms to Test Plan modernized screen (Dashio standalone page) - Refs #603
    $actions->platformAssign = "/gui/templates/platforms/platformsAssign.html?{$ctx}";
    // Test Plan Milestones modernized screen (Dashio standalone page) - Refs #647.
    // Replaces the legacy planMilestonesView.php launcher entry; the BFF
    // enforces the legacy controller right (testplan_planning) on every route,
    // aside visibility stays gated by menuGrants in aside.tpl.
    $actions->mileView = "/gui/templates/plans/planMilestones.html?{$ctx}";
    $actions->milestonesView =
      "/gui/templates/plans/planMilestones.html?{$ctx}";
    // Test Milestone Create/Edit modernized screen (Dashio standalone page) -
    // Refs #1894. Replaces the legacy planMilestonesEdit.php renderer; the BFF
    // (api/milestoneedit) enforces the legacy controller right
    // (testplan_planning) on the owning project on every route. Plan-scoped
    // (the create form needs a tplan_id), so it lives inside the guard.
    $actions->planMilestoneEdit =
      "/gui/templates/plans/planMilestoneEdit.html?{$ctx}";
    // Refs #1845: Priority Bar Chart report (legacy
    // lib/results/priorityBarChart.php: an orphan PNG endpoint whose two
    // includes - third_party/charts/charts.php and
    // lib/functions/results.class.php - no longer exist on 2.0.1, so it
    // fataled for every caller and checked NO right at all: any authenticated
    // user could read the per-keyword result breakdown of ANY test plan
    // through the unvalidated $_REQUEST['tplan_id']). The legacy file is now
    // a session-guarded shim; the report is the modern screen backed by
    // api/prioritybarchart, which enforces testplan_metrics on the OWNING
    // project + plan. Plan-scoped report -> inside the tplan_id guard.
    $actions->priorityBarChart =
      "/gui/templates/results/priorityBarChart.html?{$ctx}";
    // Refs #1067: Release Quality Gates / Go-No-Go dashboard (enhancement
    // screen, no legacy counterpart). Consolidates execution progress, pass
    // rate, failed/blocked cases, unaddressed failures and requirement
    // coverage into threshold gates + a release verdict. Backed by
    // api/qualitygate, which enforces testplan_metrics on the OWNING project
    // + plan. Plan-scoped report -> inside the tplan_id guard. Also reachable
    // from the Reports ASIDE entry via the reports_list entry
    // release_quality_gates.
    $actions->qualityGate =
      "/gui/templates/results/qualityGate.html?{$ctx}";
    // Refs #1068: Defect Intelligence dashboard (failure & defect analytics -
    // unaddressed failures, defect density per top-level suite, recurring
    // failures, distinct defect refs). Backed by api/defectintelligence, which
    // enforces testplan_metrics on the OWNING project. Also reachable from the
    // Reports ASIDE entry via the reports_list entry defect_intelligence.
    $actions->defectIntelligence =
      "/gui/templates/results/defectIntelligence.html?{$ctx}";
    // Refs #1061 / #1925: Test Strategy Report (generated, project-specific
    // strategy document assembled from the project's artifacts). Backed by
    // api/strategyreport, which enforces testplan_metrics on the OWNING
    // project. Also reachable from the Reports ASIDE entry via the reports_list
    // entry strategy_report. Project-scoped (the plan id is context only).
    $actions->strategyReport =
      "/gui/templates/results/strategyReport.html?{$ctx}";
    // Refs #1064: CI/CD Automated Result Publishing (enhancement screen, no
    // legacy counterpart - 1.9.20 had no CI/CD-facing entry point). Accepts a
    // JUnit XML (or JSON) artifact, resolves each test back to a test case
    // assigned to the plan (external id first, then name) and records one
    // execution per test on the chosen build/platform. Backed by
    // api/cicdpublish, which enforces testplan_execute (a WRITE gate) on the
    // OWNING project + plan. Plan-scoped report -> inside the tplan_id guard.
    // Also reachable from the Reports ASIDE entry via the reports_list entry
    // cicd_publish.
    $actions->cicdPublish =
      "/gui/templates/results/cicdPublish.html?{$ctx}";
    // Refs #1905: Top Level Suites Bar Chart report (legacy
    // lib/results/topLevelSuitesBarChart.php: the last orphan pChart PNG
    // endpoint - charts_data covers overall/platforms/by_keyword but NOT this
    // 4th legacy chart, results_top_level_suites). The legacy file is now a
    // session-guarded shim; the report is the modern screen backed by
    // api/toplevelsuitesbarchart, which enforces testplan_metrics on the
    // OWNING project + plan. Plan-scoped report -> inside the tplan_id guard.
    $actions->topLevelSuitesBarChart =
      "/gui/templates/results/topLevelSuitesBarChart.html?{$ctx}";
    // Refs #1906: Results by Keyword Bar Chart report (legacy
    // lib/results/keywordBarChart.php: an orphan pChart PNG endpoint).
    // charts_data draws the by_keyword pixels but exposes no standalone
    // numbers/CSV report, unlike its siblings #1845 (priority) and #1905
    // (top-level suites). The legacy file is now a session-guarded shim; the
    // report is the modern screen backed by api/keywordbarchart, which enforces
    // testplan_metrics on the OWNING project + plan. Plan-scoped report ->
    // inside the tplan_id guard.
    $actions->keywordBarChart =
      "/gui/templates/results/keywordBarChart.html?{$ctx}";
    // Refs #1972: Results by Tester Bar Chart (net-new standalone chart for
    // the 'ownerBarChart' / results_by_tester dimension that cfg/const.inc.php
    // still declares but the Charts hub never exposed). Backed by
    // api/ownerbarchart, which enforces testplan_metrics on the OWNING project
    // + plan. Plan-scoped report -> inside the tplan_id guard.
    $actions->ownerBarChart =
      "/gui/templates/results/ownerBarChart.html?{$ctx}";
    // Refs #1906: Overll Metrics by Platform report (legacy
    // lib/results/platformPieChart.php: a pChart PNG endpoint that drew ONE
    // status pie per platform_id, never rendered a Smarty template and checked
    // only the bare global testplan_metrics right - it could not prove the
    // owning project, so a globally-entitled user could read ANY plan's
    // platform totals). The legacy file is now a session-guarded shim; the
    // report is the modern screen backed by api/platformpiechart, which
    // enforces testplan_metrics on the OWNING project + plan. Plan-scoped
    // report -> inside the tplan_id guard. Also reachable from the Charts hub
    // via the "Open Metrics by Platform" per-platform pies link.
    $actions->platformPieChart =
      "/gui/templates/results/platformPieChart.html?{$ctx}";
    // Refs #1907: Overall Metrics Pie Chart report (legacy
    // lib/results/overallPieChart.php: an orphan pChart PNG endpoint that drew
    // the plan-wide execution-status distribution, never rendered a Smarty
    // template and checked only the bare global testplan_metrics right - it
    // could not prove the owning project, so a globally-entitled user could
    // read ANY plan's overall totals; it also answered a blank PNG for a
    // build-less plan, issue #634). The legacy file is now a session-guarded
    // shim; the report is the modern screen backed by api/overallpiechart,
    // which enforces testplan_metrics on the OWNING project + plan. Plan-scoped
    // report -> inside the tplan_id guard. Also reachable from the Charts hub
    // via the "Open Overall Metrics Pie Chart" link.
    $actions->overallPieChart =
      "/gui/templates/results/overallPieChart.html?{$ctx}";
  }

  // Refs #609: initialize up-front so aside rendering with no active test
  // plan (tplan_id = 0) reads a defined property instead of emitting an
  // E_WARNING "Undefined property: stdClass::$setTestUrgency" on every page.
  $actions->setTestUrgency = null;

  // Refs #1575: the legacy work-area launcher (lib/general/frmWorkArea.php)
  // is gone - every feature below resolves to its modernized Dashio screen
  // directly, exactly like the remaining $actions overrides further down.
  // The old $gui->workArea object + copy-back loop built canonical URLs via
  // 'lib/general/frmWorkArea.php?feature='; all entries are now self-contained
  // modern /gui/templates HTML links (see the overrides below). The $actions
  // map is consumed by the aside BFF (api/aside) and by legacy tl-classic
  // templates only.
  //
  // Work Areas hub - modern replacement for the legacy frmWorkArea.php
  // launcher (Refs #1971). Project-scoped (no test plan needed); the BFF
  // gates every area by the right the target screens enforce.
  $actions->workArea = "/gui/templates/general/workArea.html?{$ctx}";
  $actions->executeTest = null;
  $actions->planUpdateTC = null;
  $actions->showNewestTCV = null;
  $actions->assignTCVExecution = null;
  $actions->showMetrics = null;

  if ($tplan_id >0) {
    // Set Test Urgency modernized screen (Dashio standalone page) - Refs #605
    // Menu visibility is gated by aside.tpl via menuGrants
    // (testplan_set_urgent_testcases); the BFF enforces the legacy controller
    // right (testplan_planning) server-side on every route.
    $actions->setTestUrgency =
      "/gui/templates/plans/planUrgency.html?{$ctx}";
    // Metrics & Reports (legacy workArea feature 'showMetrics') - Refs #1575
    // Now points straight at the modernized results launcher (Refs #1568),
    // replacing the legacy frmWorkArea.php?feature=showMetrics frameset route.
    $actions->showMetrics =
      "/gui/templates/results/resultsNavigator.html?{$ctx}";
  }

  // Modernized screens (Dashio standalone pages)
  $actions->reqSpecMgmt = "/gui/templates/requirements/reqSpecMgmt.html?{$ctx}";
  // Requirement Specification Create/Edit full-screen editor - Refs #1985.
  // Replaces the standalone renderer lib/requirements/reqSpecEdit.php
  // (doAction=create|createChild|edit) + reqSpecEdit.tpl as the entry point for
  // creating a specification and editing its document id, title, type, scope
  // and (external management) requirement count. Backed by
  // api/reqspecedit, which enforces mgt_view_req AND mgt_modify_req on the
  // addressed test project before resolving it (no existence oracle).
  $actions->reqSpecEdit = "/gui/templates/requirements/reqSpecEdit.html?{$ctx}";
  // PROJECT-scoped Requirement Specification launcher - Refs #1833.
  // Replaces lib/project/project_req_spec_mgmt.php (46 lines), which showed
  // "Test project > name > Requirement Specification" plus four gated buttons
  // (New / Reorder / Import on mgt_modify_req, Export always). Note this is the
  // PROJECT entry point, distinct from the requirement-module entry point above
  // ($actions->reqSpecMgmt, already modernized): it was the last project-scoped
  // legacy controller left in the Requirements area.
  $actions->projectReqSpecMgmt =
    "/gui/templates/requirements/projectReqSpecMgmt.html?{$ctx}";
  // Requirement Specification Copy popup (Dashio standalone page) - Refs #1797.
  // NOTE on the history: both legacy reqSpecView templates only ASSIGNED
  // {$req_spec_copy_url} (dashio:53 / tl-classic:50) and never used it, and
  // reqSpecViewButtons.inc.tpl has no copy-spec button - so this popup was
  // unreachable from the 1.9.20 viewer as well. Reachable via the URL and,
  // since #1797, from the modern viewer's toolbar.
  // Replaces the `copy` / `doCopy` actions of lib/requirements/reqSpecEdit.php,
  // which rendered gui/templates/dashio/requirements/reqSpecCopy.tpl. That
  // controller checked its rights against the SESSION context only, while
  // `containerID` / `tproject_id` came straight out of the POST body, so a
  // copy could be aimed at any node of any test project; it also offered the
  // source specification as its own destination, and its target_position
  // (top / bottom) radio pair was dead UI - doCopy() called copy_to() with 4
  // arguments and never read it. The modern screen is backed by
  // api/reqspeccopy, which enforces mgt_view_req + mgt_modify_req on the
  // destination project, mgt_view_req on the project that OWNS the source,
  // proves the destination node to be a test project / requirement
  // specification of that project, refuses a destination inside the source
  // subtree, and honours the position.
  $actions->reqSpecCopy = "/gui/templates/requirements/reqSpecCopy.html?{$ctx}";
  // Requirement Specification Tree navigator (Dashio standalone page) - Refs
  // #1695. Replaces lib/requirements/reqSpecListTree.php, the 84-line legacy
  // frame that built an ExtJS tree (test project -> specification -> requirement
  // counts) through tlRequirementFilterControl::build_tree_menu() and rendered
  // reqSpecListTree.tpl; the lazy loader it pointed at,
  // lib/ajax/getrequirementnodes.php, did NO rights check at all, so any
  // authenticated user could read the requirement doc_ids/titles of ANY project.
  // That loader is now RETIRED in place as a session-guarded, non-mutating
  // 302/405 shim (Refs #1696, commit 18c9680c2) - this screen is the only
  // reader it was ever meant to serve.
  // The modern screen is backed by api/reqspectreelist, which checks
  // mgt_view_req / mgt_modify_req on the addressed project and proves every
  // node id to a specification of that project. Read-only: the write gesture
  // (move / reorder) lives in reqTreeReorder.html (Refs #1681).
  $actions->reqSpecListTree = "/gui/templates/requirements/reqSpecListTree.html?{$ctx}";
  // Requirement Coverage Tree navigator (Dashio standalone page) - Refs #1765.
  // Replaces the 1.9.20 coverage tree, whose only builder was
  // lib/functions/tlTestCaseFilterByRequirementControl.class.php (a class with
  // ZERO users in the tree, so the tree itself was already unreachable) and
  // whose lazy loader lib/ajax/getreqcoveragenodes.php stayed live over HTTP
  // with no rights check and no project scope - any authenticated user could
  // walk any test project's specification and requirement doc_ids/titles
  // (same class as bug #1696). The modern screen is backed by
  // api/reqcoveragetree, which checks mgt_view_req / mgt_modify_req on the
  // addressed project, proves every node id to that project, and reports the
  // requirement -> test case coverage (a link closed by execution is NOT
  // coverage). Read-only: assignment lives in reqTcBulkAssign.html /
  // reqTcAssign.html and the move/reorder gesture in reqTreeReorder.html.
  $actions->reqCoverageTree = "/gui/templates/requirements/reqCoverageTree.html?{$ctx}";
  // Test Case Tree navigator (Dashio standalone page) - Refs #1770. Replaces the
  // 1.9.20 test-case tree frame built by
  // lib/functions/tlTestCaseFilterControl.class.php (the LEFT FRAME of the
  // add/remove test cases, update test plan TC assignments, test urgency and
  // execution assignment work areas) and its lazy loader
  // lib/ajax/gettprojectnodes.php, which stayed live over HTTP with NO rights
  // check and no project scope - any authenticated user could walk any test
  // project's suite names, test case names and tc_external_ids (same class as
  // bugs #1696 / #1765). The modern screen is backed by api/tcprojecttree,
  // which checks mgt_view_tc / mgt_modify_tc on the addressed project BEFORE
  // resolving it, proves every node id to live under that project root and keeps
  // the legacy show_tcases / filter_node gestures. Read-only: the reorder
  // gesture lives in tcReorder.html (Refs #1660) and move/copy in
  // containerMoveTC.html (Refs #1724).
  $actions->tcProjectTree = "/gui/templates/testcases/tcProjectTree.html?{$ctx}";
  // Direct-link resolver modernized screen (Dashio standalone page) - Refs
  // #1532. Replaces the legacy linkto.php deep-link gateway for
  // linkto.php?tprojectPrefix=<prefix>&item=req&id=<doc_id>; the browser-facing
  // resolver renders gui/templates/links/directLink.html and the BFF resolves
  // prefix + doc-id into the modern reqView.html viewer.
  $actions->directLink = "/gui/templates/links/directLink.html";
  // Public share-link gateway modernized screen (Dashio standalone page) -
  // Refs #1541. Replaces the legacy lnl.php deep-link gateway for
  // lnl.php?type=exec|file|metricsdashboard&...&apikey=...; the resolver
  // screen gui/templates/links/publicLink.html resolves through the BFF and
  // the BFF caps resolver screen rendering for session-only contexts.
  $actions->publicLink = "/gui/templates/links/publicLink.html";
  // Direct Links frameset gateway modernized screen (Dashio standalone page) -
  // Refs #1677. Replaces the legacy ltx.php two-step Smarty frameset
  // (main.tpl / frmInner.tpl / workframe.tpl) for
  // ltx.php?item=exec|xta2m&build_id=&feature_id=|&tplan_id=&tcversion_id=
  // &platform_id=&user_id=; the resolver screen
  // gui/templates/links/ltxDirectLink.html resolves through the BFF, which
  // ALSO owns the testplan_execute right check and the xta2m "assigned to ME"
  // self-check the legacy inner frame skipped, and hands over to the modern
  // execSetResults.html / execNavigator.html / assignedTcOverview.html.
  $actions->ltxDirectLink = "/gui/templates/links/ltxDirectLink.html";
  // Reorder Requirements modernized screen (Dashio standalone page) - Refs
  // #1488/#1518. The Reorder toolbar button in reqSpecView.html carries the
  // real req_spec_id; this generic launcher keeps legacy pointer/template
  // parity. (Regressed by 8ef9694d3, restored Refs #1518.)
  $actions->reqReorder = "/gui/templates/requirements/reqReorder.html?{$ctx}";
  // Requirement specification tree move/re-parent modernized screen (Dashio
  // standalone page) - Refs #1681. The requirement-tree drag-and-drop had NO
  // screen at all in 1.9.20: lib/ajax/dragdroprequirementnodes.php
  // (doAction=changeParent|doReorder) performed the write with no rights
  // check, no ownership check, no same-origin proof, reading $_REQUEST so a
  // GET mutated. The modern screen re-parents a requirement into another
  // specification (top/bottom) and reorders a specification, behind
  // api/reqtreereorder. Carries req_spec_id= from the session context plus
  // the optional node_id= of the requirement to preselect.
  $actions->reqTreeReorder = "/gui/templates/requirements/reqTreeReorder.html?{$ctx}";
  // Requirements Bulk Assignment modernized screen (Dashio popup) - Refs #1595.
  // Replaces lib/requirements/reqTcAssign.php in its testsuite/bulk mode
  // (reqTcBulkAssignment.tpl). The Test Specification screen suite view
  // (testSpec.html) opens it with tsuite_id= of the selected suite; this
  // generic launcher keeps legacy deep-link/template parity.
  $actions->reqTcBulkAssign = "/gui/templates/requirements/reqTcBulkAssign.html?{$ctx}";
  // Single-test-case "Assign Requirements" modernized screen (Dashio popup) -
  // Refs #1702. Replaces the TESTCASE mode of lib/requirements/reqTcAssign.php
  // (reqTcAssign.tpl), which the #1595 shim never implemented: it redirected
  // ?edit=testcase&id=<tcase_id> to the BULK popup with a test case id in the
  // tsuite_id slot, so openReqWindow() in gui/javascript/testlink_library.js
  // silently mis-dispatched to the wrong screen. The BFF (api/reqtcassign)
  // enforces the legacy req_tcase_link_management right plus the
  // reqLinkingDisabledAfterExec gate on every route.
  // NOTE: $ctx only carries tproject_id= and tplan_id=, so this generic
  // launcher lands on the screen's "missing test case" notice. The real entry
  // point is openReqWindow(), which appends the tcase_id= of the addressed test
  // case; the assignment is kept only for deep-link parity with the sibling
  // $actions->reqTcBulkAssign above.
  $actions->reqTcAssign = "/gui/templates/requirements/reqTcAssign.html?{$ctx}";
  $actions->reqImport = "/gui/templates/requirements/reqImport.html?{$ctx}";
  $actions->printReqSpec = "/gui/templates/requirements/printReqSpec.html?{$ctx}";
  // Print Test Specification modernized screen (Dashio standalone page) -
  // Refs #982. Legacy right (testplan_metrics) is enforced by the BFF on every
  // route; aside visibility is gated by aside.tpl via menuGrants.
  $actions->printTestSpec = "/gui/templates/testcases/printTestSpec.html?{$ctx}";
  // Print Document Options popup modernized screen (Dashio standalone page) -
  // Refs #1570. Replaces lib/results/printDocOptions.php (format + print
  // preferences chooser). The BFF (api/printoptions) enforces the per-type
  // legacy right (testplan_metrics / mgt_view_req) on every route; the popup
  // forwards the clicked preferences as a tree_getPrintPreferences-style query
  // string to the modern document renderers (printTestDoc/printDocument/
  // reportPrint).
  $actions->printDocOptions =
    "/gui/templates/results/printDocOptions.html?type=testspec&{$ctx}";
  // Single Test Case Print modernized screen (Dashio standalone page) - Refs
  // #1010. Replaces lib/testcases/tcPrint.php for the printer-friendly view;
  // the BFF enforces mgt_view_tc on the owning project on every route.
  $actions->printTc = "/gui/templates/testcases/tcPrint.html?{$ctx}";
  $actions->searchReq = "/gui/templates/requirements/searchReq.html?{$ctx}";
  $actions->searchReqSpec = "/gui/templates/requirements/searchReqSpec.html?{$ctx}";
  // Requirement Specification Search FORM modernized screen (Dashio standalone
  // page) - Refs #1825. Replaces lib/requirements/reqSpecSearchForm.php (the
  // 1.9.20 page that listed the criteria and POSTed them to
  // lib/requirements/reqSpecSearch.php). Both legacy controllers are now
  // session-guarded 302 shims, and the screen hands its criteria to the
  // already-modern results screen with auto_search=1.
  $actions->reqSpecSearchForm =
    "/gui/templates/requirements/reqSpecSearchForm.html?{$ctx}";
  // Classic Requirement Search (Refs #2185). Replaces the legacy
  // reqSearchForm.php -> reqSearch.php pair with one Dashio page backed by
  // api/reqclassicsearch; the BFF checks mgt_view_req on the addressed project.
  $actions->reqClassicSearch =
    "/gui/templates/requirements/reqClassicSearch.html?{$ctx}";

  // Update Linked Test Case Versions modernized screen (Dashio standalone
  // page) - Refs #619. The legacy planUpdateTC launcher entry is gone (Refs
  // #1575); menu visibility is gated by aside.tpl via menuGrants
  // (testplan_update_linked_testcase_versions), the BFF enforces the legacy
  // controller right (testplan_planning) server-side on every route.
  if ($tplan_id > 0) {
    $actions->planUpdateTC =
      "/gui/templates/plans/planUpdateTC.html?{$ctx}";
  }

  // Assign Test Case Execution modernized screen (Dashio standalone page)
  // - Refs #655. The legacy assignTCVExecution launcher entry is gone (Refs
  // #1575); the BFF
  // enforces the legacy controller right (exec_assign_testcases) on every
  // route, aside visibility stays gated by menuGrants in aside.tpl
  // (exec_assign_testcases).
  if ($tplan_id > 0) {
    $actions->assignTCVExecution =
      "/gui/templates/execute/tcExecAssignment.html?{$ctx}";
  }

  // Remove all tester assignments from a Build modernized screen (Dashio
  // standalone page) - Refs #1434. Replaces the legacy
  // lib/plan/tc_exec_unassign_all.php flow (reached via the filter panel
  // delete_testers_from_build()); wired into tcExecAssignment.html per build.
  // The BFF (api/tcunassignall) enforces the legacy controller right
  // (testplan_planning) server-side on every route.
  if ($tplan_id > 0) {
    $actions->tcUnassignAll =
      "/gui/templates/execute/tcUnassignAll.html?{$ctx}";
  }

  // Requirement Revision Viewer modernized screen (Dashio standalone page) -
  // Refs #1435. Replaces lib/requirements/reqViewRevision.php (the read-only
  // requirement VERSION/REVISION snapshot popup reached via the legacy
  // openReqRevisionWindow() helper). The BFF (api/reqrevision) enforces
  // mgt_view_req on the OWNING project (modern parity) on every route.
  $actions->reqRevisionView =
    "/gui/templates/requirements/reqRevisionView.html?{$ctx}";

  // Requirement log-message viewer modernized screen (Dashio popup) - Refs
  // #1652. Replaces the two legacy AJAX readers lib/ajax/getreqspeclog.php
  // (req_specs_revisions.log_message) and lib/ajax/getreqlog.php
  // (req_versions / req_revisions log_message), which echoed UNESCAPED HTML and
  // performed no rights check. The BFF (api/logviewer) proves the node type,
  // enforces mgt_view_req on the OWNING project and returns the log as PLAIN
  // TEXT; type+id are supplied by the caller (reqSpecView / reqSpecCompare /
  // reqCompare open the popup per log cell).
  $actions->logViewer =
    "/gui/templates/requirements/logViewer.html?{$ctx}";

  // Show Newest Test Case Versions modernized screen (Dashio standalone
  // page) - Refs #643. The legacy showNewestTCV launcher entry is gone (Refs
  // #1575).
  // Read-only report; the BFF enforces the legacy controller right
  // (testplan_planning) server-side on every route.
  if ($tplan_id > 0) {
    $actions->showNewestTCV =
      "/gui/templates/plans/showNewestTcVersions.html?{$ctx}";
  }

  // Execute Tests modernized screen (Dashio standalone page) - Refs #662.
  // Replaces the legacy frmWorkArea executeTest launcher (execNavigator +
  // execSetResults); the BFF (api/execute) enforces the legacy controller
  // rights server-side on every route: testplan_execute for writing results,
  // exec_ro_access for the read-only variant, aside visibility stays gated by
  // menuGrants in aside.tpl.
  // Execution Navigator (modernized execNavigator.php, Refs #1562): the
  // standalone execution tree/filter screen fed by api/execnavigator. The
  // legacy lib/execute/execNavigator.php is kept as a session-guarded 302
  // shim, so both paths converge on the modern HTML screen.
  if ($tplan_id > 0) {
    $actions->executeTest =
      "/gui/templates/execute/execTest.html?{$ctx}";
    $actions->execNavigatorView =
      "/gui/templates/execute/execNavigator.html?{$ctx}";
    // Execution Dashboard (modernized execDashboard.php landing pane, Refs
    // #1496, #1511). Standalone Dashio page fed by api/execdashboard; resolves
    // the current execution context (tplan/build/platform) with the same legacy
    // precedence and exposes the REST argument triplet used by the toolbar.
    // Restored: the ASIDE entry + this action were regressively dropped by
    // 8ef9694d3 (Refs #1511).
    $actions->execDashboard =
      "/gui/templates/execute/execDashboard.html?{$ctx}";
    // Execution Export popup (modernized execExport.php, BUGID 3421) - Refs
    // #1024. Opens as a standalone Dashio page fed by api/executeexport.
    $actions->execExport =
      "/gui/templates/execute/execExport.html?{$ctx}";
    // Execution Notes popup (modernized execNotes.php, Refs #1551; its legacy
    // view twin getExecNotes.php was deleted in Refs #1139). Standalone Dashio
    // page fed by api/execnotes; deep-link
    // with exec_id=<execution id> to view/edit the free-form notes.
    $actions->execNotesView =
      "/gui/templates/execute/execNotes.html?{$ctx}";
    // Execution Notes READ-ONLY viewer (modernized lib/execute/getExecNotes.php,
    // Refs #1807; that controller was deleted in Refs #1139 - the deep link
    // below IS the entry point now). Standalone Dashio page fed by
    // api/execnotesreadonly, which
    // authorizes the OWNING test project and flattens the stored RichEdit blob
    // to escaped plain text. Deep-link with exec_id=<execution id>.
    // Opened WITHOUT exec_id it now hands over to the picker below instead of
    // dead-ending (Refs #1809).
    $actions->execNotesReadonly =
      "/gui/templates/execute/execNotesReadonly.html?{$ctx}";
    // Execution Notes PICKER (Refs #1809). Standalone Dashio page fed by
    // api/execnotespicker: lists the executions of the current test plan (which
    // of them carry notes) and opens the read-only viewer above on one of them.
    // This is the ASIDE-reachable entry point the #1807 run deferred - with no
    // exec_id the viewer alone could only render a dead-end card.
    $actions->execNotesPicker =
      "/gui/templates/execute/execNotesPicker.html?{$ctx}";
    // Bug Add / Link popup (modernized lib/execute/bugAdd.php, Refs #1560).
    // Standalone Dashio page fed by api/bugadd; the JS openers
    // (open_bug_add_window / open_bug_note_add_window) append the runtime
    // exec_id / tcstep_id / bug_id / user_action parameters.
    $actions->bugAddView = "/gui/templates/execute/bugAdd.html";
    // Test Script edit popup (modernized scriptAdd.php / scriptDelete.php,
    // Refs #1574). Standalone Dashio page fed by api/scriptedit; the JS
    // openers (open_script_add_window / deleteScript) append the runtime
    // tproject_id / tplan_id / tcversion_id / user_action parameters.
    $actions->scriptEditView = "/gui/templates/testcases/scriptEdit.html";
  }

  $gui->uri = $actions;
  $actions->keywordsAssign =
    "/gui/templates/keywords/keywordsAssign.html?{$ctx}";
  // Test Strategy section (General Overview + chapter pages for all 18
  // chapters + chapter 19 Severity Configuration). Standalone Dashio pages fed
  // by api/strategy; any authenticated user may read them (Refs #1431).
  $actions->testStrategy = "/gui/templates/strategy/testStrategy.html?{$ctx}";
  // Editable Test Strategy document registry (Refs #1943, parent #1052).
  $actions->strategyDoc = "/gui/templates/strategy/strategyDoc.html?{$ctx}";
  // Test Type Coverage matrix (Refs #1945, parent #1052): project-scoped
  // tracking of the 13 canonical test types (status / owner / description).
  $actions->testTypeCoverage = "/gui/templates/strategy/testTypeCoverage.html?{$ctx}";
  // Create Requirements from Mantis Issue XML (Refs #1960): dedicated modern twin
  // of the retired legacy controller reqCreateFromIssueMantisXML.php.
  $actions->reqMantisImport = "/gui/templates/requirements/reqMantisImport.html?{$ctx}";
  $actions->testStrategyIntro = "/gui/templates/strategy/intro.html?{$ctx}";
  $actions->testStrategyObjectives = "/gui/templates/strategy/objectives.html?{$ctx}";
  $actions->testStrategyScope = "/gui/templates/strategy/scope.html?{$ctx}";
  $actions->testStrategyApproach = "/gui/templates/strategy/approach.html?{$ctx}";
  $actions->testStrategyLevels = "/gui/templates/strategy/testLevels.html?{$ctx}";
  $actions->testStrategyTypes = "/gui/templates/strategy/testTypes.html?{$ctx}";
  $actions->testStrategyExit = "/gui/templates/strategy/exitCriteria.html?{$ctx}";
  // Exit Criteria evaluation dashboard (Refs #1953, parent #1088): assesses
  // the exit criteria of a project against a test plan (met / not met).
  $actions->exitCriteriaEvaluation = "/gui/templates/strategy/exitCriteriaEvaluation.html?{$ctx}";
  $actions->testStrategyEnvironments = "/gui/templates/strategy/environments.html?{$ctx}";
  $actions->testStrategyRoles = "/gui/templates/strategy/roles.html?{$ctx}";
  $actions->testStrategyTools = "/gui/templates/strategy/tools.html?{$ctx}";
  $actions->testStrategyCommunication = "/gui/templates/strategy/communication.html?{$ctx}";
  $actions->testStrategyDeliverables = "/gui/templates/strategy/deliverables.html?{$ctx}";
  $actions->testStrategyMetrics = "/gui/templates/strategy/metrics.html?{$ctx}";
  $actions->testStrategyRisks = "/gui/templates/strategy/risks.html?{$ctx}";
  $actions->testStrategyDefects = "/gui/templates/strategy/defectManagement.html?{$ctx}";
  $actions->testStrategyCfg = "/gui/templates/strategy/changeConfig.html?{$ctx}";
  $actions->testStrategyTraining = "/gui/templates/strategy/training.html?{$ctx}";
  $actions->testStrategyRelease = "/gui/templates/strategy/release.html?{$ctx}";
  $actions->testStrategyBugStructure = "/gui/templates/strategy/bugStructure.html?{$ctx}";
  $actions->testStrategyBugLifecycle = "/gui/templates/strategy/bugLifecycle.html?{$ctx}";
  $actions->testStrategyPerformance = "/gui/templates/strategy/nfrPerformance.html?{$ctx}";
  $actions->testStrategySecurity = "/gui/templates/strategy/nfrSecurity.html?{$ctx}";
  $actions->testStrategyUsability = "/gui/templates/strategy/nfrUsability.html?{$ctx}";
  $actions->testStrategyAccessibility = "/gui/templates/strategy/nfrAccessibility.html?{$ctx}";
  $actions->testStrategyCompatibility = "/gui/templates/strategy/nfrCompatibility.html?{$ctx}";
  $actions->testStrategyReliability = "/gui/templates/strategy/nfrReliability.html?{$ctx}";
  $actions->testStrategyMaintainability = "/gui/templates/strategy/nfrMaintainability.html?{$ctx}";
  $p2l = get_object_vars($actions);
  foreach( $p2l as $pp => $val) {
    $gui->$pp = $actions->$pp;
  }
}


/**
 *
 */
function getGrantSetWithExit(&$dbHandler,&$argsObj,&$tprojMgr,$opt=null) {

  /** redirect admin to create testproject if not found */
  $options = array('forceCreateProj' => true);
  $options = array_merge($options,(array)$opt);

  if ($options['forceCreateProj'] && $argsObj->zeroTestProjects) {
    // Refs #609 hardening: no usable session user => cannot have
    // mgt_modify_product, skip the admin redirect instead of fataling.
    if ($argsObj->user !== null &&
        $argsObj->user->hasRight($dbHandler,'mgt_modify_product')) {
      // Refs #967: point the "no test project exists" bootstrap at the
      // modernized Test Project Create/Edit screen instead of the legacy
      // projectEdit.php full-page controller (now a Dashio standalone page).
      redirect($_SESSION['basehref'] .
        'gui/templates/projects/projectEdit.html');
      exit();
    }
  }

  // User has test project rights
  // This talks about Default/Global
  //
  // key: more or less verbose
  // value: string present on rights table

  $systemWideRights = 
    array(
      'project_edit' => 'mgt_modify_product',
      'configuration' => "system_configuration",
      'usergroups' => "mgt_view_usergroups",
      'event_viewer' => "events_mgt",
      'user_mgmt' => "mgt_users",
      'plugin_management' => "mgt_plugins"
    );
      
  $r2cTranslate = 
    array(
      'reqs_view' => "mgt_view_req", 
      'monitor_req' => "monitor_requirement", 
      'reqs_edit' => "mgt_modify_req",
      'keywords_view' => "mgt_view_key",
      'keywords_edit' => "mgt_modify_key",
      'view_tc' => "mgt_view_tc",
      'view_testcase_spec' => "mgt_view_tc",
      'modify_tc' => 'mgt_modify_tc',
      'testplan_create' => 'mgt_testplan_create');

  $r2cSame = array (
    'req_tcase_link_management','keyword_assignment',
    'issuetracker_management','issuetracker_view',
    'codetracker_management','codetracker_view',
    'reqmgrsystem_management','reqmgrsystem_view',
    'platform_management','platform_view',
    'cfield_management',
    'cfield_view','cfield_assignment',
    'project_inventory_view','project_inventory_management',
    'testplan_unlink_executed_testcases',
    'testproject_delete_executed_testcases',
    'mgt_testplan_create',
    'testplan_execute','testplan_create_build',
    'testplan_metrics','testplan_planning',
    'testplan_user_role_assignment',
    'testplan_add_remove_platforms',
    'testplan_update_linked_testcase_versions',
    'testplan_set_urgent_testcases',
    'testplan_show_testcases_newest_versions',
    'testplan_milestone_overview',
    'exec_edit_notes','exec_delete','exec_ro_access',
    'exec_testcases_assigned_to_me','exec_assign_testcases');

  // Refs #609 hardening: an unusable session user holds no rights at all -
  // reuse the same all-'no' grant shape as the blind-folded case.
  if( ($forceToNo = ($argsObj->userIsBlindFolded || $argsObj->user === null)) ) {
    $tr = array_merge($systemWideRights, $r2cTranslate);
    $grants = array_fill_keys(array_keys($tr), 'no');

    foreach($r2cSame as $rr) {
      $grants[$rr] = 'no';
    }
    // getMenuVisibility() reads this key unconditionally (see issue #674):
    // the fast path must return the SAME object shape as the normal path
    // below, where the key is initialized at 'no' before being evaluated.
    $grants['tproject_user_role_assignment'] = 'no';
    // inventory grants must stay int 1/0 (see below) - 'no' is truthy and
    // would make aside.tpl render the Inventory link
    $grants['project_inventory_view'] = 0;
    $grants['project_inventory_management'] = 0;
    return (object)$grants;      
  }  
  
  // Go ahead, continue with the analysis
  // First get system wide rights
  foreach ($systemWideRights as $humankey => $right) {
    $grants[$humankey] = $argsObj->user->hasRight($dbHandler,$right); 
  }

  foreach ($r2cTranslate as $humankey => $right) {
    $grants[$humankey] = 
      $argsObj->user->hasRight($dbHandler,$right,$argsObj->tproject_id,$argsObj->tplan_id); 
  }


  foreach ($r2cSame as $right) {
    $grants[$right] = 
      $argsObj->user->hasRight($dbHandler,$right,$argsObj->tproject_id,$argsObj->tplan_id); 
  }


  // check right ONLY if option is enabled
  $tprojOpt = $tprojMgr->getOptions($argsObj->tproject_id);
  // getOptions() returns false when the serialized options blob can not be
  // unserialized, and an empty object when the test project id does not exist
  // (e.g. no test project selected). Guard before dereferencing.
  // Inventory grants are ALWAYS int 1/0 (never the string 'no', which is
  // truthy and made templates render the link while inventory was disabled).
  $grants['project_inventory_view'] = 0;
  $grants['project_inventory_management'] = 0;
  if( !empty($tprojOpt->inventoryEnabled) ) {
    $invr = array('project_inventory_view','project_inventory_management');
    foreach($invr as $r){
      $grants[$r] = 0;
      if ($argsObj->user !== null) {
        // hasRight() strips inventory rights from project roles because they
        // live in $g_propRights_global (propagation model). Check the
        // project role directly so project-level assignments work.
        $has = ($argsObj->user->hasRight($dbHandler,$r) == 'yes');
        if (!$has && $argsObj->tproject_id > 0
            && isset($argsObj->user->tprojectRoles[$argsObj->tproject_id])) {
          $pr = $argsObj->user->tprojectRoles[$argsObj->tproject_id];
          if (!empty($pr->rights) && is_array($pr->rights)) {
            foreach ($pr->rights as $ro) {
              if ($ro->name === $r) { $has = true; break; }
            }
          }
        }
        if ($has) { $grants[$r] = 1; }
      }
    }
  }

  // Refs #488: use the function parameter $dbHandler - the old code passed
  // UNDEFINED locals ($dbH/$db), which only worked because hasRight() takes
  // the handler by reference (silent null autovivification) and never
  // dereferences it when $getAccess=false.
  $grants['tproject_user_role_assignment'] = "no";
  if( $argsObj->user->hasRight($dbHandler,"testproject_user_role_assignment",
    $argsObj->tproject_id,-1) == "yes" ||
      $argsObj->user->hasRight($dbHandler,"user_role_assignment",null,-1) == "yes" ) {
      $grants['tproject_user_role_assignment'] = "yes";
  }
  return (object)$grants;  
}

/**
 *
 */
function getAccess(&$gui) {
  $k2l = array('codetracker','issuetracker','platform','reqmgrsystem');
  foreach($k2l as $ak) {
    $access[$ak] = 'no';
    $p_m = $ak . '_management';
    $p_v = $ak . '_view';
    $m_val = property_exists($gui->grants, $p_m) ? $gui->grants->$p_m : 'no';
    $v_val = property_exists($gui->grants, $p_v) ? $gui->grants->$p_v : 'no';
    if( 'yes' == $m_val || 'yes' == $v_val ) {
      $access[$ak] = 'yes';
    }
  }
  return $access;
}


/**
 *
 *
 */
function getMenuVisibility(&$gui) 
{
  $showMenu = getFirstLevelMenuStructure();

  // The Dashboard is the app landing page (also reachable via the header
  // logo); it requires no project/plan grant, so always show its menu entry.
  $showMenu['dashboard'] = true;

  if($gui->tproject_id > 0  && 
     (   $gui->grants->view_tc == "yes" 
      || $gui->grants->reqs_view == "yes" 
      || $gui->grants->reqs_edit == "yes") ) {
    $showMenu['search'] = true;
  }

  // Always show system and projects menus so users can manage projects
  // and access admin functions even when no test project is selected.
  if($gui->grants->cfield_assignment == "yes" ||
     $gui->grants->cfield_management == "yes" || 
     $gui->grants->issuetracker_management == "yes" || 
     $gui->grants->codetracker_management == "yes" || 
     $gui->grants->issuetracker_view == "yes" ||
     $gui->grants->codetracker_view == "yes" ||
     $gui->grants->reqmgrsystem_management == "yes" ||
     $gui->grants->reqmgrsystem_view == "yes" ||
     $gui->tproject_id == 0) {
    $showMenu['system'] = true;
  }

  if($gui->grants->project_edit == "yes" || 
     $gui->grants->tproject_user_role_assignment == "yes" ||
     $gui->grants->cfield_management == "yes" || 
     $gui->grants->platform_management == "yes" || 
     $gui->grants->keywords_view == "yes" ||
     $gui->tproject_id == 0) {
    $showMenu['projects'] = true;
  }

  if ( $gui->tproject_id > 0  && 
       //$gui->opt_requirements == true && TO REACTIVATE
       ($gui->grants->reqs_view == "yes" || 
        $gui->grants->reqs_edit == "yes" ||
        $gui->grants->monitor_req == "yes" || 
        $gui->grants->req_tcase_link_management == "yes") ) {
    $showMenu['requirements_design'] = true;
  }

  if($gui->tproject_id > 0  && 
     ($gui->grants->view_tc == "yes") ) {
    $showMenu['tests_design'] = true;
  }

  if($gui->tproject_id > 0  && 
     ($gui->grants->testplan_planning == "yes" ||
      $gui->grants->mgt_testplan_create == "yes" || 
      $gui->grants->testplan_user_role_assignment == "yes" ||
      $gui->grants->testplan_create_build == "yes") ) {
    $showMenu['plans'] = true;
  }

  if ($gui->tproject_id > 0  
      && $gui->tplan_id > 0 
      && ($gui->grants->testplan_execute == "yes" || 
          $gui->grants->exec_ro_access == "yes") ) {
    $showMenu['execution'] = true;
  }

  if($gui->tproject_id > 0 && $gui->tplan_id > 0) { 
    $showMenu['reports'] = true;
  }

  return $showMenu;
}

/**
 *
 */
function setSystemWideActiveMenuOFF() 
{
  $items = getFirstLevelMenuStructure();
  foreach( $items as $ky => $dm) {
    $items[$ky] = '';
  }
  return $items;
}

/**
 *
 */
function getFirstLevelMenuStructure() 
{
  return array('dashboard' => false,
               'search' => false,
               'system'=> false,
               'projects' => false,
               'plugins' => false,
               'documentation' => false,
               'requirements_design' => false,
               'tests_design' => false,
               'plans' => false,
               'execution' => false,
               'reports' => false,
              );
}


/**
 *
 *
 */
function doTestPlanSetup(&$gui) {
  $loop2do = count($gui->tplanSet);
  if( $loop2do == 0 ) {
    return $gui->tplan_id;
  }

  $index = 0;
  $found = 0;
  for($idx = 0; $idx < $loop2do; $idx++) {
    if( $gui->tplanSet[$idx]['id'] == $gui->tplan_id ) {
      $found = 1;
      $index = $idx;
      break;
    }
  }

  if( $found == 0 ) {
    $index = 0;
    $gui->tplan_id = $gui->tplanSet[$index]['id'];
  } 

  $gui->tplanSet[$index]['selected']=1;

  return $gui->tplan_id;
}

/**
 *
 */
function initContext()
{
  $_REQUEST = strings_stripSlashes($_REQUEST);
  $context = new stdClass();
  $env = '';
  $k2ctx = array('tproject_id' => 0,
                 'tplan_id' => 0,
                 'form_token' => 0);
  foreach ($k2ctx as $prop => $defa) {
    $context->$prop = isset($_REQUEST[$prop]) ? $_REQUEST[$prop] : $defa;
    if( is_numeric($defa) ) {
      $context->$prop = intval($context->$prop);    
    } 
    if ($env != '') {
      $env .= "&";
    }
    $env .= "$prop=" . $context->$prop;
  }

  return array($context,$env);
}



/*
 * rights check 
 */
function pageAccessCheck(&$db, &$user, $context) 
{
  $tplan_id = 0;
  if (property_exists($context,'tplan_id')) {
    $tplan_id = $context->tplan_id;
  }

  
  $checkAnd = true;
  foreach ($context->rightsAnd as $ri) {
    // $user->hasRight() needs refactoring to return ALWAYS boolean
    //                   right now it seems will return 
    //                   false or null -> for FALSE
    //                   'yes' -> for TRUE !!! 
    $boolCheck = ($user->hasRight($db,$ri,$context->tproject_id,$tplan_id,true) == 'yes');
    $checkAnd &= $boolCheck;
  }
 
  $checkOr = true;
  if ($checkAnd) {
    $checkOr = false;
    foreach ($context->rightsAnd as $ri) {
      $checkOr = $user->hasRight($db,$ri,
                            $context->tproject_id,
                            $tplan_id,true);
      if ($checkOr) {
        break;
      }
    }
  }

  if ($checkAnd == false && $checkOr == false) {
    $script = basename($_SERVER['PHP_SELF']);
    $action = 'Access Req Feature';
    $msg = TLS("audit_security_user_right_missing",
               $user->login,$script,$action); 
    logAuditEvent($msg, $action,$user->dbID,"users");
    throw new Exception($msg, 1);
  }
}

/**
 *
 */
function XSS_StringScriptSafe($content) 
{
  $needle = [];
  $needle[] = "<script";
  $needle[] = "< s c r i p t";

  foreach ($needle as $ne) {
    if (stripos($content, $ne) !== FALSE) {
      return false;
    }
  }
  return true;
}