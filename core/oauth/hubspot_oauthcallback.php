<?php
/* Copyright (C) 2026		SuperAdmin					<bonnet@dites.team>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    hubspot/core/oauth/hubspot_oauthcallback.php
 * \ingroup hubspot
 * \brief   OAuth2 callback handler for HubSpot authentication
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
$tmp  = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i    = strlen($tmp) - 1;
$j    = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../../../../main.inc.php")) {
	$res = @include "../../../../main.inc.php";
}
if (!$res && file_exists("../../../../../main.inc.php")) {
	$res = @include "../../../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/hubspot/class/HubspotApi.class.php');

/**
 * @var Conf     $conf
 * @var DoliDB   $db
 * @var Translate $langs
 * @var User     $user
 */

// Security check
if (!$user->admin) {
	accessforbidden();
}

$langs->loadLangs(array('admin', 'hubspot@hubspot'));

$setupPageUrl = dol_buildpath('/hubspot/admin/setup.php', 1);

// Build the redirect URI (this page URL)
global $dolibarr_main_url_root;
$urlwithouturlroot = preg_replace('/'.preg_quote(DOL_URL_ROOT, '/').'$/i', '', trim($dolibarr_main_url_root));
$urlwithroot       = $urlwithouturlroot.DOL_URL_ROOT;
$redirectUri       = $urlwithroot.'/custom/hubspot/core/oauth/hubspot_oauthcallback.php';

$code             = GETPOST('code', 'alpha');
$state            = GETPOST('state', 'alpha');
$error            = GETPOST('error', 'alpha');
$errorDescription = GETPOST('error_description', 'alpha');

/*
 * Actions
 */

// Step 1: No code yet — redirect to HubSpot authorization page
if (empty($code) && empty($error)) {
	$clientId = getDolGlobalString('HUBSPOT_CLIENTID');
	if (empty($clientId)) {
		setEventMessages($langs->trans('HubSpotClientIdMissing'), null, 'errors');
		header('Location: '.$setupPageUrl);
		exit();
	}

	// Generate and store CSRF state token
	$stateToken = bin2hex(random_bytes(16));
	$_SESSION['hubspot_oauth_state']    = $stateToken;
	$_SESSION['hubspot_oauth_backtourl'] = $setupPageUrl;

	// HubSpot OAuth2 scopes required for CRM sync
	$scopes = implode(' ', array(
		'crm.objects.contacts.read',
		'crm.objects.contacts.write',
		'crm.objects.companies.read',
		'crm.objects.companies.write',
		'crm.objects.products.read',
		'crm.objects.products.write',
		'crm.objects.deals.read',
		'crm.objects.deals.write',
	));

	$params = array(
		'client_id'     => $clientId,
		'redirect_uri'  => $redirectUri,
		'scope'         => $scopes,
		'response_type' => 'code',
		'state'         => $stateToken,
	);

	$authorizeUrl = HubspotApi::OAUTH_AUTHORIZE_URL.'?'.http_build_query($params);

	header('Location: '.$authorizeUrl);
	exit();
}

// Step 2: HubSpot returned an error
if (!empty($error)) {
	$msg = $langs->trans('HubSpotOAuthError').': '.dol_escape_htmltag($error);
	if ($errorDescription) {
		$msg .= ' - '.dol_escape_htmltag($errorDescription);
	}
	setEventMessages($msg, null, 'errors');
	header('Location: '.$setupPageUrl);
	exit();
}

// Step 3: HubSpot returned a code — exchange for tokens
if (!empty($code)) {
	// Validate CSRF state
	$expectedState = $_SESSION['hubspot_oauth_state'] ?? '';
	if (empty($state) || $state !== $expectedState) {
		setEventMessages($langs->trans('HubSpotOAuthStateMismatch'), null, 'errors');
		dol_syslog('HubSpotOAuthCallback: state mismatch, expected='.$expectedState.' got='.$state, LOG_WARNING);
		header('Location: '.$setupPageUrl);
		exit();
	}
	unset($_SESSION['hubspot_oauth_state']);

	$hubspotApi = new HubspotApi($db, $conf);
	$tokenData  = $hubspotApi->exchangeCodeForTokens($code, $redirectUri);

	if ($tokenData === false) {
		setEventMessages($langs->trans('HubSpotOAuthTokenError').': '.$hubspotApi->error, null, 'errors');
		dol_syslog('HubSpotOAuthCallback: failed to exchange code: '.$hubspotApi->error, LOG_ERR);
	} else {
		setEventMessages($langs->trans('HubSpotOAuthSuccess'), null, 'mesgs');
		dol_syslog('HubSpotOAuthCallback: token obtained successfully', LOG_INFO);
	}

	$backtourl = $_SESSION['hubspot_oauth_backtourl'] ?? $setupPageUrl;
	unset($_SESSION['hubspot_oauth_backtourl']);

	header('Location: '.$backtourl);
	exit();
}

// Fallback
header('Location: '.$setupPageUrl);
exit();
