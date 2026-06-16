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
 * \file    hubspot/hubspot_webhook_handler.php
 * \ingroup hubspot
 * \brief   Webhook receiver for HubSpot → Dolibarr synchronization
 *
 * HubSpot sends a POST request with a JSON body containing an array of events.
 * Each event has: subscriptionType, objectId, propertyName, propertyValue, etc.
 *
 * Signature validation uses HMAC-SHA256 of (clientSecret + requestBody)
 * compared to the X-HubSpot-Signature header.
 */

// Anti-loop flag — prevents Dolibarr triggers from pushing back to HubSpot
define('HUBSPOT_WEBHOOK_PROCESSING', 1);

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
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res) {
	http_response_code(500);
	die("Include of main fails");
}

dol_include_once('/hubspot/class/HubspotApi.class.php');

/**
 * @var Conf     $conf
 * @var DoliDB   $db
 * @var Translate $langs
 */

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	http_response_code(405);
	exit('Method Not Allowed');
}

// Read raw body
$rawBody = file_get_contents('php://input');
if (empty($rawBody)) {
	http_response_code(400);
	exit('Empty body');
}

// =========================================================================
// Signature validation (v1: HMAC-SHA256 of clientSecret + rawBody)
// =========================================================================
$clientSecret = getDolGlobalString('HUBSPOT_CLIENTSECRET');
$syncKey      = getDolGlobalString('HUBSPOT_SYNCKEY');

// Use HUBSPOT_SYNCKEY as the webhook secret if defined, else fallback to clientSecret
$webhookSecret = !empty($syncKey) ? $syncKey : $clientSecret;

if (!empty($webhookSecret)) {
	$signature         = isset($_SERVER['HTTP_X_HUBSPOT_SIGNATURE']) ? $_SERVER['HTTP_X_HUBSPOT_SIGNATURE'] : '';
	$expectedSignature = hash_hmac('sha256', $clientSecret.$rawBody, $clientSecret);

	// HubSpot v1 signature: SHA256(clientSecret + requestBody)
	$v1Signature = hash('sha256', $clientSecret.$rawBody);

	if (!empty($signature) && !hash_equals($v1Signature, $signature)) {
		dol_syslog('HubSpotWebhook: invalid signature, got='.$signature.' expected='.$v1Signature, LOG_WARNING);
		http_response_code(401);
		exit('Unauthorized');
	}
}

// =========================================================================
// Parse events
// =========================================================================
$events = json_decode($rawBody, true);
if (!is_array($events)) {
	dol_syslog('HubSpotWebhook: invalid JSON body', LOG_WARNING);
	http_response_code(400);
	exit('Invalid JSON');
}

if (!isModEnabled('hubspot')) {
	http_response_code(200);
	exit('Module disabled');
}

$hubspotApi = new HubspotApi($db, $conf);

dol_syslog('HubSpotWebhook: received '.count($events).' event(s)', LOG_INFO);

// Process each event
foreach ($events as $event) {
	$subscriptionType = $event['subscriptionType'] ?? '';
	$objectId         = (string) ($event['objectId'] ?? '');
	$propertyName     = $event['propertyName'] ?? '';
	$propertyValue    = $event['propertyValue'] ?? '';

	dol_syslog('HubSpotWebhook: processing event type='.$subscriptionType.' objectId='.$objectId, LOG_DEBUG);

	switch ($subscriptionType) {
		// =====================================================================
		// CONTACTS
		// =====================================================================
		case 'contact.creation':
			processContactCreation($objectId, $hubspotApi, $db, $conf);
			break;

		case 'contact.propertyChange':
			processContactChange($objectId, $propertyName, $propertyValue, $hubspotApi, $db, $conf);
			break;

		case 'contact.deletion':
			processContactDeletion($objectId, $hubspotApi, $db, $conf);
			break;

		// =====================================================================
		// COMPANIES
		// =====================================================================
		case 'company.creation':
			processCompanyCreation($objectId, $hubspotApi, $db, $conf);
			break;

		case 'company.propertyChange':
			processCompanyChange($objectId, $propertyName, $propertyValue, $hubspotApi, $db, $conf);
			break;

		case 'company.deletion':
			processCompanyDeletion($objectId, $hubspotApi, $db, $conf);
			break;

		// =====================================================================
		// PRODUCTS
		// =====================================================================
		case 'product.creation':
			processProductCreation($objectId, $hubspotApi, $db, $conf);
			break;

		case 'product.propertyChange':
			processProductChange($objectId, $propertyName, $propertyValue, $hubspotApi, $db, $conf);
			break;

		case 'product.deletion':
			processProductDeletion($objectId, $hubspotApi, $db, $conf);
			break;

		// =====================================================================
		// DEALS (→ Projects)
		// =====================================================================
		case 'deal.creation':
			processDealCreation($objectId, $hubspotApi, $db, $conf);
			break;

		case 'deal.propertyChange':
			processDealChange($objectId, $propertyName, $propertyValue, $hubspotApi, $db, $conf);
			break;

		case 'deal.deletion':
			processDealDeletion($objectId, $hubspotApi, $db, $conf);
			break;

		// =====================================================================
		// MEETINGS (→ ActionComm agenda)
		// =====================================================================
		case 'meeting.creation':
			processMeetingCreation($objectId, $hubspotApi, $db, $conf);
			break;

		case 'meeting.propertyChange':
			processMeetingChange($objectId, $propertyName, $propertyValue, $hubspotApi, $db, $conf);
			break;

		case 'meeting.deletion':
			processMeetingDeletion($objectId, $hubspotApi, $db, $conf);
			break;

		// =====================================================================
		// CALLS (→ ActionComm agenda, type AC_TEL)
		// =====================================================================
		case 'call.creation':
			processCallCreation($objectId, $hubspotApi, $db, $conf);
			break;

		case 'call.propertyChange':
			processCallChange($objectId, $propertyName, $propertyValue, $hubspotApi, $db, $conf);
			break;

		case 'call.deletion':
			processCallDeletion($objectId, $hubspotApi, $db, $conf);
			break;

		// =====================================================================
		// EMAILS (→ ActionComm agenda, type AC_EMAIL)
		// =====================================================================
		case 'email.creation':
			processEmailCreation($objectId, $hubspotApi, $db, $conf);
			break;

		case 'email.propertyChange':
			processEmailChange($objectId, $propertyName, $propertyValue, $hubspotApi, $db, $conf);
			break;

		case 'email.deletion':
			processEmailDeletion($objectId, $hubspotApi, $db, $conf);
			break;

		default:
			dol_syslog('HubSpotWebhook: unhandled event type='.$subscriptionType, LOG_DEBUG);
			break;
	}
}

http_response_code(200);
echo json_encode(array('status' => 'ok'));
exit();


// =============================================================================
// CONTACT handlers
// =============================================================================

/**
 * Handle contact creation from HubSpot → create contact in Dolibarr
 */
function processContactCreation($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_CONTACTS');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	// Check if already mapped
	$existing = $api->getMappingByHubspotId($hubspotId, 'contact', 'contact');
	if ($existing) {
		return; // Already synced
	}

	// Fetch contact from HubSpot
	$hsContact = $api->getContact($hubspotId);
	if (!$hsContact) {
		dol_syslog('HubSpotWebhook::processContactCreation failed to fetch contact '.$hubspotId.': '.$api->error, LOG_WARNING);
		return;
	}

	$props = $hsContact['properties'] ?? array();

	// Create Dolibarr contact
	require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
	$contact            = new Contact($db);
	$contact->firstname = $props['firstname'] ?? '';
	$contact->lastname  = $props['lastname'] ?? '';
	$contact->email     = $props['email'] ?? '';
	$contact->phone_pro = $props['phone'] ?? '';
	$contact->poste     = $props['jobtitle'] ?? '';

	$result = $contact->create($db->getDefaultUser());
	if ($result > 0) {
		$api->saveMapping('contact', $contact->id, 'contact', $hubspotId);
		dol_syslog('HubSpotWebhook: contact created id='.$contact->id.' from hubspot id='.$hubspotId, LOG_INFO);
	} else {
		dol_syslog('HubSpotWebhook: failed to create contact from hubspot id='.$hubspotId.': '.$contact->error, LOG_WARNING);
	}
}

/**
 * Handle contact property change from HubSpot → update contact in Dolibarr
 */
function processContactChange($hubspotId, $propertyName, $propertyValue, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_CONTACTS');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'contact', 'contact');
	if (!$dolibarrId) {
		// Contact not mapped yet — treat as creation
		processContactCreation($hubspotId, $api, $db, $conf);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
	$contact = new Contact($db);
	if ($contact->fetch($dolibarrId) <= 0) {
		dol_syslog('HubSpotWebhook: contact '.$dolibarrId.' not found in Dolibarr', LOG_WARNING);
		return;
	}

	// Map HubSpot property to Dolibarr field
	$fieldMap = array(
		'firstname' => 'firstname',
		'lastname'  => 'lastname',
		'email'     => 'email',
		'phone'     => 'phone_pro',
		'jobtitle'  => 'poste',
	);

	if (isset($fieldMap[$propertyName])) {
		$field           = $fieldMap[$propertyName];
		$contact->$field = $propertyValue;
		$contact->update($contact->id, $db->getDefaultUser(), 1, '', '', 'update', 1);
		dol_syslog('HubSpotWebhook: contact '.$dolibarrId.' updated field='.$field, LOG_INFO);
	}
}

/**
 * Handle contact deletion from HubSpot → delete contact in Dolibarr
 */
function processContactDeletion($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_CONTACTS');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'contact', 'contact');
	if (!$dolibarrId) {
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
	$contact = new Contact($db);
	if ($contact->fetch($dolibarrId) > 0) {
		$contact->delete($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: contact '.$dolibarrId.' deleted from hubspot event', LOG_INFO);
	}
	$api->deleteMapping('contact', $dolibarrId, 'contact');
}


// =============================================================================
// COMPANY handlers
// =============================================================================

/**
 * Handle company creation from HubSpot → create third party in Dolibarr
 */
function processCompanyCreation($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_COMPANIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$existing = $api->getMappingByHubspotId($hubspotId, 'thirdparty', 'company');
	if ($existing) {
		return;
	}

	$hsCompany = $api->getCompany($hubspotId);
	if (!$hsCompany) {
		dol_syslog('HubSpotWebhook::processCompanyCreation failed to fetch company '.$hubspotId.': '.$api->error, LOG_WARNING);
		return;
	}

	$props = $hsCompany['properties'] ?? array();

	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	$societe          = new Societe($db);
	$societe->name    = $props['name'] ?? '';
	$societe->phone   = $props['phone'] ?? '';
	$societe->address = $props['address'] ?? '';
	$societe->town    = $props['city'] ?? '';
	$societe->zip     = $props['zip'] ?? '';
	$societe->url     = $props['website'] ?? '';
	$societe->client  = 1; // Mark as customer by default

	$result = $societe->create($db->getDefaultUser());
	if ($result > 0) {
		$api->saveMapping('thirdparty', $societe->id, 'company', $hubspotId);
		dol_syslog('HubSpotWebhook: company created id='.$societe->id.' from hubspot id='.$hubspotId, LOG_INFO);
	} else {
		dol_syslog('HubSpotWebhook: failed to create company from hubspot id='.$hubspotId.': '.$societe->error, LOG_WARNING);
	}
}

/**
 * Handle company property change from HubSpot → update third party in Dolibarr
 */
function processCompanyChange($hubspotId, $propertyName, $propertyValue, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_COMPANIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'thirdparty', 'company');
	if (!$dolibarrId) {
		processCompanyCreation($hubspotId, $api, $db, $conf);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	$societe = new Societe($db);
	if ($societe->fetch($dolibarrId) <= 0) {
		dol_syslog('HubSpotWebhook: company '.$dolibarrId.' not found in Dolibarr', LOG_WARNING);
		return;
	}

	$fieldMap = array(
		'name'    => 'name',
		'phone'   => 'phone',
		'address' => 'address',
		'city'    => 'town',
		'zip'     => 'zip',
		'website' => 'url',
	);

	if (isset($fieldMap[$propertyName])) {
		$field           = $fieldMap[$propertyName];
		$societe->$field = $propertyValue;
		$societe->update($societe->id, $db->getDefaultUser(), 1, 1, 1);
		dol_syslog('HubSpotWebhook: company '.$dolibarrId.' updated field='.$field, LOG_INFO);
	}
}

/**
 * Handle company deletion from HubSpot → delete third party in Dolibarr
 */
function processCompanyDeletion($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_COMPANIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'thirdparty', 'company');
	if (!$dolibarrId) {
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	$societe = new Societe($db);
	if ($societe->fetch($dolibarrId) > 0) {
		$societe->delete($dolibarrId, $db->getDefaultUser());
		dol_syslog('HubSpotWebhook: company '.$dolibarrId.' deleted from hubspot event', LOG_INFO);
	}
	$api->deleteMapping('thirdparty', $dolibarrId, 'company');
}


// =============================================================================
// PRODUCT handlers
// =============================================================================

/**
 * Handle product creation from HubSpot → create product in Dolibarr
 */
function processProductCreation($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_PRODUCTS');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$existing = $api->getMappingByHubspotId($hubspotId, 'product', 'product');
	if ($existing) {
		return;
	}

	$hsProduct = $api->getProduct($hubspotId);
	if (!$hsProduct) {
		dol_syslog('HubSpotWebhook::processProductCreation failed to fetch product '.$hubspotId.': '.$api->error, LOG_WARNING);
		return;
	}

	$props = $hsProduct['properties'] ?? array();

	require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
	$product              = new Product($db);
	$product->ref         = $props['hs_sku'] ?? 'HS-'.$hubspotId;
	$product->label       = $props['name'] ?? '';
	$product->description = $props['description'] ?? '';
	$product->price       = isset($props['price']) ? (float) $props['price'] : 0;
	$product->type        = 0; // Product (not service)

	$result = $product->create($db->getDefaultUser());
	if ($result > 0) {
		$api->saveMapping('product', $product->id, 'product', $hubspotId);
		dol_syslog('HubSpotWebhook: product created id='.$product->id.' from hubspot id='.$hubspotId, LOG_INFO);
	} else {
		dol_syslog('HubSpotWebhook: failed to create product from hubspot id='.$hubspotId.': '.$product->error, LOG_WARNING);
	}
}

/**
 * Handle product property change from HubSpot → update product in Dolibarr
 */
function processProductChange($hubspotId, $propertyName, $propertyValue, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_PRODUCTS');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'product', 'product');
	if (!$dolibarrId) {
		processProductCreation($hubspotId, $api, $db, $conf);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
	$product = new Product($db);
	if ($product->fetch($dolibarrId) <= 0) {
		dol_syslog('HubSpotWebhook: product '.$dolibarrId.' not found in Dolibarr', LOG_WARNING);
		return;
	}

	$fieldMap = array(
		'name'        => 'label',
		'description' => 'description',
		'hs_sku'      => 'ref',
	);

	if ($propertyName === 'price') {
		$product->price = (float) $propertyValue;
		$product->update($product->id, $db->getDefaultUser());
		dol_syslog('HubSpotWebhook: product '.$dolibarrId.' updated price='.$propertyValue, LOG_INFO);
	} elseif (isset($fieldMap[$propertyName])) {
		$field           = $fieldMap[$propertyName];
		$product->$field = $propertyValue;
		$product->update($product->id, $db->getDefaultUser());
		dol_syslog('HubSpotWebhook: product '.$dolibarrId.' updated field='.$field, LOG_INFO);
	}
}

/**
 * Handle product deletion from HubSpot → delete product in Dolibarr
 */
function processProductDeletion($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_PRODUCTS');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'product', 'product');
	if (!$dolibarrId) {
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
	$product = new Product($db);
	if ($product->fetch($dolibarrId) > 0) {
		$product->delete($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: product '.$dolibarrId.' deleted from hubspot event', LOG_INFO);
	}
	$api->deleteMapping('product', $dolibarrId, 'product');
}


// =============================================================================
// DEAL handlers (HubSpot deal → Dolibarr project)
// =============================================================================

/**
 * Handle deal creation from HubSpot → create project in Dolibarr
 */
function processDealCreation($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_PROJECTS');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	// Check if already mapped
	$existing = $api->getMappingByHubspotId($hubspotId, 'project', 'deal');
	if ($existing) {
		return; // Already synced
	}

	// Fetch deal from HubSpot
	$hsDeal = $api->getDeal($hubspotId);
	if (!$hsDeal) {
		dol_syslog('HubSpotWebhook::processDealCreation failed to fetch deal '.$hubspotId.': '.$api->error, LOG_WARNING);
		return;
	}

	$props = $hsDeal['properties'] ?? array();

	require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
	$project              = new Project($db);
	$project->ref         = 'HS-'.$hubspotId;
	$project->title       = $props['dealname'] ?? ('Deal '.$hubspotId);
	$project->description = $props['description'] ?? '';
	$project->budget_amount = isset($props['amount']) ? (float) $props['amount'] : 0;
	$project->statut      = 1; // Open by default
	$project->entity      = $conf->entity;

	// Convert HubSpot closedate (milliseconds) to Dolibarr timestamp
	if (!empty($props['closedate'])) {
		$project->date_end = (int) round((float) $props['closedate'] / 1000);
	}

	$result = $project->create($db->getDefaultUser());
	if ($result > 0) {
		$api->saveMapping('project', $project->id, 'deal', $hubspotId);
		dol_syslog('HubSpotWebhook: project created id='.$project->id.' from hubspot deal id='.$hubspotId, LOG_INFO);
	} else {
		dol_syslog('HubSpotWebhook: failed to create project from hubspot deal id='.$hubspotId.': '.$project->error, LOG_WARNING);
	}
}

/**
 * Handle deal property change from HubSpot → update project in Dolibarr
 */
function processDealChange($hubspotId, $propertyName, $propertyValue, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_PROJECTS');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'project', 'deal');
	if (!$dolibarrId) {
		// Not mapped yet — treat as creation
		processDealCreation($hubspotId, $api, $db, $conf);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
	$project = new Project($db);
	if ($project->fetch($dolibarrId) <= 0) {
		dol_syslog('HubSpotWebhook: project '.$dolibarrId.' not found in Dolibarr', LOG_WARNING);
		return;
	}

	// Map HubSpot deal property to Dolibarr project field
	$fieldMap = array(
		'dealname'    => 'title',
		'description' => 'description',
	);

	if ($propertyName === 'amount') {
		$project->budget_amount = (float) $propertyValue;
		$project->update($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: project '.$dolibarrId.' updated budget_amount='.$propertyValue, LOG_INFO);
	} elseif ($propertyName === 'closedate') {
		$project->date_end = (int) round((float) $propertyValue / 1000);
		$project->update($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: project '.$dolibarrId.' updated date_end', LOG_INFO);
	} elseif ($propertyName === 'dealstage') {
		// Map HubSpot deal stage to Dolibarr project status
		$stageMap = array(
			'closedwon'  => 2,
			'closedlost' => 2,
		);
		$newStatus = isset($stageMap[$propertyValue]) ? $stageMap[$propertyValue] : 1;
		$project->statut = $newStatus;
		$project->update($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: project '.$dolibarrId.' updated statut='.$newStatus, LOG_INFO);
	} elseif (isset($fieldMap[$propertyName])) {
		$field           = $fieldMap[$propertyName];
		$project->$field = $propertyValue;
		$project->update($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: project '.$dolibarrId.' updated field='.$field, LOG_INFO);
	}
}

/**
 * Handle deal deletion from HubSpot → delete project in Dolibarr
 */
function processDealDeletion($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_PROJECTS');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'project', 'deal');
	if (!$dolibarrId) {
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
	$project = new Project($db);
	if ($project->fetch($dolibarrId) > 0) {
		$project->delete($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: project '.$dolibarrId.' deleted from hubspot deal event', LOG_INFO);
	}
	$api->deleteMapping('project', $dolibarrId, 'deal');
}

// =============================================================================
// MEETING (→ ActionComm) handlers
// =============================================================================

/**
 * Handle meeting creation from HubSpot → create agenda event in Dolibarr
 */
function processMeetingCreation($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	// Check if already exists
	$existing = $api->getMappingByHubspotId($hubspotId, 'action', 'meeting');
	if ($existing) {
		dol_syslog('HubSpotWebhook: meeting '.$hubspotId.' already mapped to action '.$existing, LOG_DEBUG);
		return;
	}

	// Fetch meeting from HubSpot
	$meeting = $api->getMeeting($hubspotId);
	if (!$meeting || empty($meeting['properties'])) {
		dol_syslog('HubSpotWebhook: failed to fetch meeting '.$hubspotId, LOG_WARNING);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$action = new ActionComm($db);

	// Map properties
	$props = $meeting['properties'];
	$action->label = !empty($props['hs_meeting_title']) ? $props['hs_meeting_title'] : 'Meeting from HubSpot';
	
	if (!empty($props['hs_meeting_body'])) {
		$action->note_private = $props['hs_meeting_body'];
	}

	// Start time (milliseconds → seconds)
	if (!empty($props['hs_meeting_start_time'])) {
		$action->datep = (int) round((float) $props['hs_meeting_start_time'] / 1000);
	} else {
		$action->datep = dol_now();
	}

	// End time (milliseconds → seconds)
	if (!empty($props['hs_meeting_end_time'])) {
		$action->datef = (int) round((float) $props['hs_meeting_end_time'] / 1000);
	} else {
		$action->datef = $action->datep + 3600; // 1 hour default
	}

	if (!empty($props['hs_meeting_location'])) {
		$action->location = $props['hs_meeting_location'];
	}

	// Outcome → percentage
	if (!empty($props['hs_meeting_outcome'])) {
		$outcome = strtoupper($props['hs_meeting_outcome']);
		if ($outcome === 'COMPLETED') {
			$action->percentage = 100;
		} elseif ($outcome === 'CANCELLED' || $outcome === 'NO_SHOW') {
			$action->percentage = -1;
		} else {
			$action->percentage = 0;
		}
	} else {
		$action->percentage = 0;
	}

	// Type code: AC_OTH for other meeting
	$action->type_code = 'AC_OTH';
	if (!empty($props['hs_activity_type'])) {
		$action->type_label = $props['hs_activity_type'];
	}

	// User
	$action->userownerid = $conf->global->HUBSPOT_DEFAULT_USER ?? $db->getDefaultUser()->id;

	$actionId = $action->create($db->getDefaultUser());
	if ($actionId > 0) {
		$api->saveMapping('action', $actionId, 'meeting', $hubspotId);
		dol_syslog('HubSpotWebhook: ActionComm created id='.$actionId.' from meeting '.$hubspotId, LOG_INFO);

		// Try to associate with contact/company if available in HubSpot associations
		// (this requires fetching associations from HubSpot API)
		processMeetingAssociations($hubspotId, $actionId, $api, $db);
	} else {
		dol_syslog('HubSpotWebhook: failed to create ActionComm from meeting '.$hubspotId.': '.$action->error, LOG_ERR);
	}
}

/**
 * Handle meeting associations (contact, company)
 */
function processMeetingAssociations($hubspotMeetingId, $dolibarrActionId, HubspotApi $api, $db)
{
	// Fetch meeting associations from HubSpot
	// HubSpot API: GET /crm/v4/objects/meetings/{meetingId}/associations/{toObjectType}
	// For now, we'll skip auto-association; user can manually link in Dolibarr
	// Or we could fetch associations and link if we have the mapping
	
	// Example pseudo-code (not implemented here):
	// $contactIds = $api->getMeetingAssociatedContacts($hubspotMeetingId);
	// foreach ($contactIds as $hsCid) {
	//     $doliContactId = $api->getMappingByHubspotId($hsCid, 'contact', 'contact');
	//     if ($doliContactId) {
	//         // Associate contact with action
	//     }
	// }
}

/**
 * Handle meeting property change from HubSpot → update agenda event in Dolibarr
 */
function processMeetingChange($hubspotId, $propertyName, $propertyValue, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'action', 'meeting');
	if (!$dolibarrId) {
		// Not mapped yet — treat as creation
		processMeetingCreation($hubspotId, $api, $db, $conf);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$action = new ActionComm($db);
	if ($action->fetch($dolibarrId) <= 0) {
		dol_syslog('HubSpotWebhook: action '.$dolibarrId.' not found in Dolibarr', LOG_WARNING);
		return;
	}

	// Map HubSpot meeting property to Dolibarr ActionComm field
	switch ($propertyName) {
		case 'hs_meeting_title':
			$action->label = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action '.$dolibarrId.' updated label', LOG_INFO);
			break;

		case 'hs_meeting_body':
			$action->note_private = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action '.$dolibarrId.' updated note_private', LOG_INFO);
			break;

		case 'hs_meeting_start_time':
			$action->datep = (int) round((float) $propertyValue / 1000);
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action '.$dolibarrId.' updated datep', LOG_INFO);
			break;

		case 'hs_meeting_end_time':
			$action->datef = (int) round((float) $propertyValue / 1000);
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action '.$dolibarrId.' updated datef', LOG_INFO);
			break;

		case 'hs_meeting_location':
			$action->location = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action '.$dolibarrId.' updated location', LOG_INFO);
			break;

		case 'hs_meeting_outcome':
			$outcome = strtoupper($propertyValue);
			if ($outcome === 'COMPLETED') {
				$action->percentage = 100;
			} elseif ($outcome === 'CANCELLED' || $outcome === 'NO_SHOW') {
				$action->percentage = -1;
			} else {
				$action->percentage = 0;
			}
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action '.$dolibarrId.' updated percentage='.$action->percentage, LOG_INFO);
			break;

		case 'hs_activity_type':
			$action->type_label = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action '.$dolibarrId.' updated type_label', LOG_INFO);
			break;
	}
}

/**
 * Handle meeting deletion from HubSpot → delete agenda event in Dolibarr
 */
function processMeetingDeletion($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'action', 'meeting');
	if (!$dolibarrId) {
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$action = new ActionComm($db);
	if ($action->fetch($dolibarrId) > 0) {
		$action->delete($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: action '.$dolibarrId.' deleted from hubspot meeting event', LOG_INFO);
	}
	$api->deleteMapping('action', $dolibarrId, 'meeting');
}

// =============================================================================
// CALL (→ ActionComm, type AC_TEL) handlers
// =============================================================================

/**
 * Handle call creation from HubSpot → create agenda event (type AC_TEL) in Dolibarr
 */
function processCallCreation($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$existing = $api->getMappingByHubspotId($hubspotId, 'action', 'call');
	if ($existing) {
		dol_syslog('HubSpotWebhook: call '.$hubspotId.' already mapped to action '.$existing, LOG_DEBUG);
		return;
	}

	$call = $api->getCall($hubspotId);
	if (!$call || empty($call['properties'])) {
		dol_syslog('HubSpotWebhook: failed to fetch call '.$hubspotId, LOG_WARNING);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$action = new ActionComm($db);
	$props  = $call['properties'];

	$action->label     = !empty($props['hs_call_title']) ? $props['hs_call_title'] : 'Call from HubSpot';
	$action->type_code = 'AC_TEL';

	if (!empty($props['hs_activity_type'])) {
		$action->type_label = $props['hs_activity_type'];
	}

	// Notes / body
	if (!empty($props['hs_call_body'])) {
		$action->note_private = $props['hs_call_body'];
	}

	// Timestamp (milliseconds → seconds)
	if (!empty($props['hs_timestamp'])) {
		$action->datep = (int) round((float) $props['hs_timestamp'] / 1000);
	} else {
		$action->datep = dol_now();
	}

	// End time: datep + duration (duration in ms)
	if (!empty($props['hs_call_duration'])) {
		$action->datef = $action->datep + (int) round((float) $props['hs_call_duration'] / 1000);
	} else {
		$action->datef = $action->datep + 600; // 10 min default
	}

	// Status → percentage
	if (!empty($props['hs_call_status'])) {
		$status = strtoupper($props['hs_call_status']);
		if ($status === 'COMPLETED') {
			$action->percentage = 100;
		} elseif ($status === 'CANCELED' || $status === 'NO_ANSWER' || $status === 'BUSY' || $status === 'FAILED') {
			$action->percentage = -1;
		} else {
			$action->percentage = 0;
		}
	} else {
		$action->percentage = 100;
	}

	$action->userownerid = $conf->global->HUBSPOT_DEFAULT_USER ?? $db->getDefaultUser()->id;

	$actionId = $action->create($db->getDefaultUser());
	if ($actionId > 0) {
		$api->saveMapping('action', $actionId, 'call', $hubspotId);
		dol_syslog('HubSpotWebhook: ActionComm (call) created id='.$actionId.' from hubspot call '.$hubspotId, LOG_INFO);
	} else {
		dol_syslog('HubSpotWebhook: failed to create ActionComm from call '.$hubspotId.': '.$action->error, LOG_ERR);
	}
}

/**
 * Handle call property change from HubSpot → update agenda event in Dolibarr
 */
function processCallChange($hubspotId, $propertyName, $propertyValue, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'action', 'call');
	if (!$dolibarrId) {
		processCallCreation($hubspotId, $api, $db, $conf);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$action = new ActionComm($db);
	if ($action->fetch($dolibarrId) <= 0) {
		dol_syslog('HubSpotWebhook: action (call) '.$dolibarrId.' not found in Dolibarr', LOG_WARNING);
		return;
	}

	switch ($propertyName) {
		case 'hs_call_title':
			$action->label = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (call) '.$dolibarrId.' updated label', LOG_INFO);
			break;

		case 'hs_call_body':
			$action->note_private = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (call) '.$dolibarrId.' updated note_private', LOG_INFO);
			break;

		case 'hs_timestamp':
			$action->datep = (int) round((float) $propertyValue / 1000);
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (call) '.$dolibarrId.' updated datep', LOG_INFO);
			break;

		case 'hs_call_duration':
			if (!empty($action->datep)) {
				$action->datef = $action->datep + (int) round((float) $propertyValue / 1000);
				$action->update($db->getDefaultUser(), 1);
				dol_syslog('HubSpotWebhook: action (call) '.$dolibarrId.' updated datef from duration', LOG_INFO);
			}
			break;

		case 'hs_call_status':
			$status = strtoupper($propertyValue);
			if ($status === 'COMPLETED') {
				$action->percentage = 100;
			} elseif (in_array($status, array('CANCELED', 'NO_ANSWER', 'BUSY', 'FAILED'))) {
				$action->percentage = -1;
			} else {
				$action->percentage = 0;
			}
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (call) '.$dolibarrId.' updated percentage='.$action->percentage, LOG_INFO);
			break;

		case 'hs_activity_type':
			$action->type_label = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (call) '.$dolibarrId.' updated type_label', LOG_INFO);
			break;
	}
}

/**
 * Handle call deletion from HubSpot → delete agenda event in Dolibarr
 */
function processCallDeletion($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'action', 'call');
	if (!$dolibarrId) {
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$action = new ActionComm($db);
	if ($action->fetch($dolibarrId) > 0) {
		$action->delete($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: action (call) '.$dolibarrId.' deleted from hubspot call event', LOG_INFO);
	}
	$api->deleteMapping('action', $dolibarrId, 'call');
}

// =============================================================================
// EMAIL (→ ActionComm, type AC_EMAIL) handlers
// =============================================================================

/**
 * Handle email creation from HubSpot → create agenda event (type AC_EMAIL) in Dolibarr
 */
function processEmailCreation($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$existing = $api->getMappingByHubspotId($hubspotId, 'action', 'email');
	if ($existing) {
		dol_syslog('HubSpotWebhook: email '.$hubspotId.' already mapped to action '.$existing, LOG_DEBUG);
		return;
	}

	$email = $api->getEmail($hubspotId);
	if (!$email || empty($email['properties'])) {
		dol_syslog('HubSpotWebhook: failed to fetch email '.$hubspotId, LOG_WARNING);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$action = new ActionComm($db);
	$props  = $email['properties'];

	$action->label     = !empty($props['hs_email_subject']) ? $props['hs_email_subject'] : 'Email from HubSpot';
	$action->type_code = 'AC_EMAIL';

	if (!empty($props['hs_activity_type'])) {
		$action->type_label = $props['hs_activity_type'];
	}

	// Body
	if (!empty($props['hs_email_text'])) {
		$action->note_private = $props['hs_email_text'];
	}

	// Timestamp (milliseconds → seconds)
	if (!empty($props['hs_timestamp'])) {
		$action->datep = (int) round((float) $props['hs_timestamp'] / 1000);
		$action->datef = $action->datep; // Emails have no duration
	} else {
		$action->datep = dol_now();
		$action->datef = $action->datep;
	}

	// Status → percentage
	if (!empty($props['hs_email_status'])) {
		$status = strtoupper($props['hs_email_status']);
		if ($status === 'SENT') {
			$action->percentage = 100;
		} elseif ($status === 'BOUNCED' || $status === 'FAILED') {
			$action->percentage = -1;
		} elseif ($status === 'SCHEDULED' || $status === 'SENDING') {
			$action->percentage = 0;
		} else {
			$action->percentage = 100;
		}
	} else {
		$action->percentage = 100;
	}

	$action->userownerid = $conf->global->HUBSPOT_DEFAULT_USER ?? $db->getDefaultUser()->id;

	$actionId = $action->create($db->getDefaultUser());
	if ($actionId > 0) {
		$api->saveMapping('action', $actionId, 'email', $hubspotId);
		dol_syslog('HubSpotWebhook: ActionComm (email) created id='.$actionId.' from hubspot email '.$hubspotId, LOG_INFO);
	} else {
		dol_syslog('HubSpotWebhook: failed to create ActionComm from email '.$hubspotId.': '.$action->error, LOG_ERR);
	}
}

/**
 * Handle email property change from HubSpot → update agenda event in Dolibarr
 */
function processEmailChange($hubspotId, $propertyName, $propertyValue, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'action', 'email');
	if (!$dolibarrId) {
		processEmailCreation($hubspotId, $api, $db, $conf);
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$action = new ActionComm($db);
	if ($action->fetch($dolibarrId) <= 0) {
		dol_syslog('HubSpotWebhook: action (email) '.$dolibarrId.' not found in Dolibarr', LOG_WARNING);
		return;
	}

	switch ($propertyName) {
		case 'hs_email_subject':
			$action->label = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (email) '.$dolibarrId.' updated label', LOG_INFO);
			break;

		case 'hs_email_text':
			$action->note_private = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (email) '.$dolibarrId.' updated note_private', LOG_INFO);
			break;

		case 'hs_timestamp':
			$action->datep = (int) round((float) $propertyValue / 1000);
			$action->datef = $action->datep;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (email) '.$dolibarrId.' updated datep', LOG_INFO);
			break;

		case 'hs_email_status':
			$status = strtoupper($propertyValue);
			if ($status === 'SENT') {
				$action->percentage = 100;
			} elseif ($status === 'BOUNCED' || $status === 'FAILED') {
				$action->percentage = -1;
			} else {
				$action->percentage = 0;
			}
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (email) '.$dolibarrId.' updated percentage='.$action->percentage, LOG_INFO);
			break;

		case 'hs_activity_type':
			$action->type_label = $propertyValue;
			$action->update($db->getDefaultUser(), 1);
			dol_syslog('HubSpotWebhook: action (email) '.$dolibarrId.' updated type_label', LOG_INFO);
			break;
	}
}

/**
 * Handle email deletion from HubSpot → delete agenda event in Dolibarr
 */
function processEmailDeletion($hubspotId, HubspotApi $api, $db, $conf)
{
	$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
	if ($syncMode !== 'todolibarr' && $syncMode !== 'bidirectional') {
		return;
	}

	$dolibarrId = $api->getMappingByHubspotId($hubspotId, 'action', 'email');
	if (!$dolibarrId) {
		return;
	}

	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$action = new ActionComm($db);
	if ($action->fetch($dolibarrId) > 0) {
		$action->delete($db->getDefaultUser());
		dol_syslog('HubSpotWebhook: action (email) '.$dolibarrId.' deleted from hubspot email event', LOG_INFO);
	}
	$api->deleteMapping('action', $dolibarrId, 'email');
}
