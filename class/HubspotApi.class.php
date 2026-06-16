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
 * \file    hubspot/class/HubspotApi.class.php
 * \ingroup hubspot
 * \brief   Class to interact with HubSpot CRM REST API v3
 */

/**
 * Class HubspotApi
 * Handles all communication with the HubSpot REST API (OAuth2 + CRM v3)
 */
class HubspotApi
{
	const API_BASE         = 'https://api.hubapi.com';
	const OAUTH_TOKEN_URL  = 'https://api.hubapi.com/oauth/v3/token';
	const OAUTH_AUTHORIZE_URL = 'https://app.hubspot.com/oauth/authorize';

	/** @var DoliDB */
	private $db;

	/** @var Conf */
	private $conf;

	/** @var string Current access token */
	private $accessToken = '';

	/** @var string Last error message */
	public $error = '';

	/**
	 * Constructor
	 *
	 * @param DoliDB $db   Database handler
	 * @param Conf   $conf Configuration object
	 */
	public function __construct($db, $conf)
	{
		$this->db   = $db;
		$this->conf = $conf;
	}

	// =========================================================================
	// OAUTH2
	// =========================================================================

	/**
	 * Get a valid access token, refreshing if necessary
	 *
	 * @return string|false Access token or false on error
	 */
	public function getAccessToken()
	{
		$accessToken  = getDolGlobalString('HUBSPOT_ACCESS_TOKEN');
		$tokenExpiry  = getDolGlobalInt('HUBSPOT_ACCESS_TOKEN_EXPIRY');

		if ($accessToken && $tokenExpiry > dol_now()) {
			$this->accessToken = $accessToken;
			return $accessToken;
		}

		$refreshToken = getDolGlobalString('HUBSPOT_REFRESH_TOKEN');
		if (empty($refreshToken)) {
			$this->error = 'No refresh token available. Please connect to HubSpot first.';
			return false;
		}

		return $this->refreshAccessToken($refreshToken);
	}

	/**
	 * Refresh the access token using the refresh token
	 *
	 * @param string $refreshToken The refresh token
	 * @return string|false New access token or false on error
	 */
	public function refreshAccessToken($refreshToken)
	{
		$clientId     = getDolGlobalString('HUBSPOT_CLIENTID');
		$clientSecret = getDolGlobalString('HUBSPOT_CLIENTSECRET');

		if (empty($clientId) || empty($clientSecret)) {
			$this->error = 'Client ID or Client Secret not configured.';
			return false;
		}

		$data = array(
			'grant_type'    => 'refresh_token',
			'client_id'     => $clientId,
			'client_secret' => $clientSecret,
			'refresh_token' => $refreshToken,
		);

		$response = $this->httpPost(self::OAUTH_TOKEN_URL, $data, false);
		if ($response === false) {
			return false;
		}

		$json = json_decode($response, true);
		if (empty($json['access_token'])) {
			$this->error = 'Failed to refresh token: '.(!empty($json['message']) ? $json['message'] : 'Unknown error');
			return false;
		}

		$expiry = dol_now() + (int)($json['expires_in'] ?? 1800) - 60;
		dolibarr_set_const($this->db, 'HUBSPOT_ACCESS_TOKEN', $json['access_token'], 'chaine', 0, '', $this->conf->entity);
		dolibarr_set_const($this->db, 'HUBSPOT_ACCESS_TOKEN_EXPIRY', $expiry, 'chaine', 0, '', $this->conf->entity);

		if (!empty($json['refresh_token'])) {
			dolibarr_set_const($this->db, 'HUBSPOT_REFRESH_TOKEN', $json['refresh_token'], 'chaine', 0, '', $this->conf->entity);
		}

		$this->accessToken = $json['access_token'];
		return $json['access_token'];
	}

	/**
	 * Exchange authorization code for tokens (initial OAuth flow)
	 *
	 * @param string $code        Authorization code from HubSpot
	 * @param string $redirectUri Redirect URI used in the authorization request
	 * @return array|false Token data or false on error
	 */
	public function exchangeCodeForTokens($code, $redirectUri)
	{
		$clientId     = getDolGlobalString('HUBSPOT_CLIENTID');
		$clientSecret = getDolGlobalString('HUBSPOT_CLIENTSECRET');

		$data = array(
			'grant_type'    => 'authorization_code',
			'client_id'     => $clientId,
			'client_secret' => $clientSecret,
			'redirect_uri'  => $redirectUri,
			'code'          => $code,
		);

		$response = $this->httpPost(self::OAUTH_TOKEN_URL, $data, false);
		if ($response === false) {
			return false;
		}

		$json = json_decode($response, true);
		if (empty($json['access_token'])) {
			$this->error = 'Failed to exchange code for token: '.(!empty($json['message']) ? $json['message'] : json_encode($json));
			return false;
		}

		$expiry = dol_now() + (int)($json['expires_in'] ?? 1800) - 60;
		dolibarr_set_const($this->db, 'HUBSPOT_ACCESS_TOKEN', $json['access_token'], 'chaine', 0, '', $this->conf->entity);
		dolibarr_set_const($this->db, 'HUBSPOT_ACCESS_TOKEN_EXPIRY', $expiry, 'chaine', 0, '', $this->conf->entity);

		if (!empty($json['refresh_token'])) {
			dolibarr_set_const($this->db, 'HUBSPOT_REFRESH_TOKEN', $json['refresh_token'], 'chaine', 0, '', $this->conf->entity);
		}

		$this->accessToken = $json['access_token'];
		return $json;
	}

	// =========================================================================
	// CONTACTS  /crm/v3/objects/contacts
	// =========================================================================

	/**
	 * Get a contact from HubSpot by ID
	 *
	 * @param string $contactId HubSpot contact ID
	 * @param array  $properties Properties to retrieve
	 * @return array|false Contact data or false on error
	 */
	public function getContact($contactId, $properties = array('firstname', 'lastname', 'email', 'phone', 'jobtitle'))
	{
		$params   = array('properties' => implode(',', $properties));
		$response = $this->apiGet('/crm/v3/objects/contacts/'.urlencode($contactId), $params);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Search contacts by email
	 *
	 * @param string $email Email address to search for
	 * @return array|false Contact data or false
	 */
	public function searchContactByEmail($email)
	{
		$data = array(
			'filterGroups' => array(
				array(
					'filters' => array(
						array(
							'propertyName' => 'email',
							'operator'     => 'EQ',
							'value'        => $email,
						),
					),
				),
			),
			'properties' => array('firstname', 'lastname', 'email', 'phone', 'jobtitle'),
			'limit'      => 1,
		);
		$response = $this->apiPost('/crm/v3/objects/contacts/search', $data);
		if ($response === false) {
			return false;
		}
		if (!empty($response['results'])) {
			return $response['results'][0];
		}
		return false;
	}

	/**
	 * Get the HubSpot company IDs associated with a contact
	 *
	 * @param string $contactId HubSpot contact ID
	 * @return array Array of associated HubSpot company IDs (may be empty)
	 */
	public function getContactAssociatedCompanies($contactId)
	{
		$response = $this->apiGet('/crm/v3/objects/contacts/'.urlencode($contactId).'/associations/companies');
		if ($response === false) {
			return array();
		}
		$ids = array();
		if (!empty($response['results'])) {
			foreach ($response['results'] as $assoc) {
				if (!empty($assoc['id'])) {
					$ids[] = $assoc['id'];
				}
			}
		}
		return $ids;
	}

	/**
	 * List all contacts from HubSpot (handles pagination automatically)
	 *
	 * @param array  $properties Properties to retrieve
	 * @param int    $limit      Max results per page (max 100)
	 * @return array|false Array of contact objects or false on error
	 */
	public function listContacts($properties = array('firstname', 'lastname', 'email', 'phone', 'jobtitle'), $limit = 100)
	{
		$all   = array();
		$after = null;

		do {
			$params = array(
				'properties' => implode(',', $properties),
				'limit'      => $limit,
			);
			if ($after !== null) {
				$params['after'] = $after;
			}

			$response = $this->apiGet('/crm/v3/objects/contacts', $params);
			if ($response === false) {
				return false;
			}

			if (!empty($response['results'])) {
				$all = array_merge($all, $response['results']);
			}

			$after = $response['paging']['next']['after'] ?? null;
		} while ($after !== null);

		return $all;
	}

	/**
	 * Create a contact in HubSpot
	 *
	 * @param array $properties Contact properties (firstname, lastname, email, phone, jobtitle…)
	 * @return array|false Created contact data or false on error
	 */
	public function createContact($properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPost('/crm/v3/objects/contacts', $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Update a contact in HubSpot
	 *
	 * @param string $contactId  HubSpot contact ID
	 * @param array  $properties Properties to update
	 * @return array|false Updated contact data or false on error
	 */
	public function updateContact($contactId, $properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPatch('/crm/v3/objects/contacts/'.urlencode($contactId), $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Delete (archive) a contact in HubSpot
	 *
	 * @param string $contactId HubSpot contact ID
	 * @return bool True on success, false on error
	 */
	public function deleteContact($contactId)
	{
		return $this->apiDelete('/crm/v3/objects/contacts/'.urlencode($contactId));
	}

	// =========================================================================
	// COMPANIES  /crm/v3/objects/companies
	// =========================================================================

	/**
	 * Get a company from HubSpot by ID
	 *
	 * @param string $companyId HubSpot company ID
	 * @param array  $properties Properties to retrieve
	 * @return array|false Company data or false on error
	 */
	public function getCompany($companyId, $properties = array('name', 'phone', 'address', 'city', 'zip', 'country', 'website'))
	{
		$params   = array('properties' => implode(',', $properties));
		$response = $this->apiGet('/crm/v3/objects/companies/'.urlencode($companyId), $params);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Search companies by name
	 *
	 * @param string $name Company name to search for
	 * @return array|false Company data or false
	 */
	public function searchCompanyByName($name)
	{
		$data = array(
			'filterGroups' => array(
				array(
					'filters' => array(
						array(
							'propertyName' => 'name',
							'operator'     => 'EQ',
							'value'        => $name,
						),
					),
				),
			),
			'properties' => array('name', 'phone', 'address', 'city', 'zip', 'country', 'website'),
			'limit'      => 1,
		);
		$response = $this->apiPost('/crm/v3/objects/companies/search', $data);
		if ($response === false) {
			return false;
		}
		if (!empty($response['results'])) {
			return $response['results'][0];
		}
		return false;
	}

	/**
	 * List all companies from HubSpot (handles pagination automatically)
	 *
	 * @param array  $properties Properties to retrieve
	 * @param int    $limit      Max results per page (max 100)
	 * @return array|false Array of company objects or false on error
	 */
	public function listCompanies($properties = array('name', 'phone', 'address', 'city', 'zip', 'country', 'website'), $limit = 100)
	{
		$all    = array();
		$after  = null;

		do {
			$params = array(
				'properties' => implode(',', $properties),
				'limit'      => $limit,
			);
			if ($after !== null) {
				$params['after'] = $after;
			}

			$response = $this->apiGet('/crm/v3/objects/companies', $params);
			if ($response === false) {
				return false;
			}

			if (!empty($response['results'])) {
				$all = array_merge($all, $response['results']);
			}

			$after = $response['paging']['next']['after'] ?? null;
		} while ($after !== null);

		return $all;
	}

	/**
	 * Create a company in HubSpot
	 *
	 * @param array $properties Company properties (name, phone, address, city, zip, country, website…)
	 * @return array|false Created company data or false on error
	 */
	public function createCompany($properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPost('/crm/v3/objects/companies', $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Update a company in HubSpot
	 *
	 * @param string $companyId  HubSpot company ID
	 * @param array  $properties Properties to update
	 * @return array|false Updated company data or false on error
	 */
	public function updateCompany($companyId, $properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPatch('/crm/v3/objects/companies/'.urlencode($companyId), $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Delete (archive) a company in HubSpot
	 *
	 * @param string $companyId HubSpot company ID
	 * @return bool True on success, false on error
	 */
	public function deleteCompany($companyId)
	{
		return $this->apiDelete('/crm/v3/objects/companies/'.urlencode($companyId));
	}

	// =========================================================================
	// PRODUCTS  /crm/v3/objects/products
	// =========================================================================

	/**
	 * Get a product from HubSpot by ID
	 *
	 * @param string $productId HubSpot product ID
	 * @param array  $properties Properties to retrieve
	 * @return array|false Product data or false on error
	 */
	public function getProduct($productId, $properties = array('name', 'description', 'price', 'hs_sku'))
	{
		$params   = array('properties' => implode(',', $properties));
		$response = $this->apiGet('/crm/v3/objects/products/'.urlencode($productId), $params);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Create a product in HubSpot
	 *
	 * @param array $properties Product properties (name, description, price, hs_sku…)
	 * @return array|false Created product data or false on error
	 */
	public function createProduct($properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPost('/crm/v3/objects/products', $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Update a product in HubSpot
	 *
	 * @param string $productId  HubSpot product ID
	 * @param array  $properties Properties to update
	 * @return array|false Updated product data or false on error
	 */
	public function updateProduct($productId, $properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPatch('/crm/v3/objects/products/'.urlencode($productId), $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Delete (archive) a product in HubSpot
	 *
	 * @param string $productId HubSpot product ID
	 * @return bool True on success, false on error
	 */
	public function deleteProduct($productId)
	{
		return $this->apiDelete('/crm/v3/objects/products/'.urlencode($productId));
	}

	// =========================================================================
	// DEALS  /crm/v3/objects/deals
	// =========================================================================

	/**
	 * Get a deal from HubSpot by ID
	 *
	 * @param string $dealId     HubSpot deal ID
	 * @param array  $properties Properties to retrieve
	 * @return array|false Deal data or false on error
	 */
	public function getDeal($dealId, $properties = array('dealname', 'amount', 'dealstage', 'pipeline', 'closedate', 'description'))
	{
		$params   = array('properties' => implode(',', $properties));
		$response = $this->apiGet('/crm/v3/objects/deals/'.urlencode($dealId), $params);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * List all deals from HubSpot (handles pagination automatically)
	 *
	 * @param array $properties Properties to retrieve
	 * @param int   $limit      Max results per page (max 100)
	 * @return array|false Array of deal objects or false on error
	 */
	public function listDeals($properties = array('dealname', 'amount', 'dealstage', 'pipeline', 'closedate', 'description'), $limit = 100)
	{
		$all   = array();
		$after = null;

		do {
			$params = array(
				'properties' => implode(',', $properties),
				'limit'      => $limit,
			);
			if ($after !== null) {
				$params['after'] = $after;
			}

			$response = $this->apiGet('/crm/v3/objects/deals', $params);
			if ($response === false) {
				return false;
			}

			if (!empty($response['results'])) {
				$all = array_merge($all, $response['results']);
			}

			$after = $response['paging']['next']['after'] ?? null;
		} while ($after !== null);

		return $all;
	}

	/**
	 * Create a deal in HubSpot
	 *
	 * @param array $properties Deal properties (dealname, amount, dealstage, pipeline, closedate, description…)
	 * @return array|false Created deal data or false on error
	 */
	public function createDeal($properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPost('/crm/v3/objects/deals', $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Update a deal in HubSpot
	 *
	 * @param string $dealId     HubSpot deal ID
	 * @param array  $properties Properties to update
	 * @return array|false Updated deal data or false on error
	 */
	public function updateDeal($dealId, $properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPatch('/crm/v3/objects/deals/'.urlencode($dealId), $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Delete (archive) a deal in HubSpot
	 *
	 * @param string $dealId HubSpot deal ID
	 * @return bool True on success, false on error
	 */
	public function deleteDeal($dealId)
	{
		return $this->apiDelete('/crm/v3/objects/deals/'.urlencode($dealId));
	}

	// =========================================================================
	// ACTIVITIES  /crm/v3/objects/meetings  /crm/v3/objects/calls
	// =========================================================================

	/**
	 * Get a meeting from HubSpot by ID
	 *
	 * @param string $meetingId  HubSpot meeting ID
	 * @param array  $properties Properties to retrieve
	 * @return array|false Meeting data or false on error
	 */
	public function getMeeting($meetingId, $properties = array('hs_meeting_title', 'hs_meeting_body', 'hs_meeting_start_time', 'hs_meeting_end_time', 'hs_meeting_location', 'hs_meeting_outcome', 'hs_activity_type'))
	{
		$params   = array('properties' => implode(',', $properties));
		$response = $this->apiGet('/crm/v3/objects/meetings/'.urlencode($meetingId), $params);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * List all meetings from HubSpot (handles pagination automatically)
	 *
	 * @param array $properties Properties to retrieve
	 * @param int   $limit      Max results per page (max 100)
	 * @return array|false Array of meeting objects or false on error
	 */
	public function listMeetings($properties = array('hs_meeting_title', 'hs_meeting_body', 'hs_meeting_start_time', 'hs_meeting_end_time', 'hs_meeting_location', 'hs_meeting_outcome', 'hs_activity_type'), $limit = 100)
	{
		$all   = array();
		$after = null;

		do {
			$params = array(
				'properties' => implode(',', $properties),
				'limit'      => $limit,
			);
			if ($after !== null) {
				$params['after'] = $after;
			}

			$response = $this->apiGet('/crm/v3/objects/meetings', $params);
			if ($response === false) {
				return false;
			}

			if (!empty($response['results'])) {
				$all = array_merge($all, $response['results']);
			}

			$after = $response['paging']['next']['after'] ?? null;
		} while ($after !== null);

		return $all;
	}

	/**
	 * Create a meeting in HubSpot
	 *
	 * @param array $properties Meeting properties
	 * @param array $associations Optional associations (contacts, companies, deals)
	 * @return array|false Created meeting data or false on error
	 */
	public function createMeeting($properties, $associations = array())
	{
		$data = array('properties' => $properties);
		if (!empty($associations)) {
			$data['associations'] = $associations;
		}
		$response = $this->apiPost('/crm/v3/objects/meetings', $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Update a meeting in HubSpot
	 *
	 * @param string $meetingId  HubSpot meeting ID
	 * @param array  $properties Properties to update
	 * @return array|false Updated meeting data or false on error
	 */
	public function updateMeeting($meetingId, $properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPatch('/crm/v3/objects/meetings/'.urlencode($meetingId), $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Delete (archive) a meeting in HubSpot
	 *
	 * @param string $meetingId HubSpot meeting ID
	 * @return bool True on success, false on error
	 */
	public function deleteMeeting($meetingId)
	{
		return $this->apiDelete('/crm/v3/objects/meetings/'.urlencode($meetingId));
	}

	/**
	 * Associate a meeting with a contact in HubSpot
	 *
	 * @param string $meetingId HubSpot meeting ID
	 * @param string $contactId HubSpot contact ID
	 * @return bool True on success, false on error
	 */
	public function associateMeetingToContact($meetingId, $contactId)
	{
		$response = $this->apiPut(
			'/crm/v3/objects/meetings/'.urlencode($meetingId).'/associations/contacts/'.urlencode($contactId).'/meeting_event_to_contact'
		);
		return ($response !== false);
	}

	/**
	 * Associate a meeting with a company in HubSpot
	 *
	 * @param string $meetingId HubSpot meeting ID
	 * @param string $companyId HubSpot company ID
	 * @return bool True on success, false on error
	 */
	public function associateMeetingToCompany($meetingId, $companyId)
	{
		$response = $this->apiPut(
			'/crm/v3/objects/meetings/'.urlencode($meetingId).'/associations/companies/'.urlencode($companyId).'/meeting_event_to_company'
		);
		return ($response !== false);
	}

	/**
	 * Get contact IDs associated with a meeting
	 *
	 * @param string $meetingId HubSpot meeting ID
	 * @return array Array of associated contact IDs
	 */
	public function getMeetingAssociatedContacts($meetingId)
	{
		$response = $this->apiGet('/crm/v3/objects/meetings/'.urlencode($meetingId).'/associations/contacts');
		if ($response === false) {
			return array();
		}
		$ids = array();
		if (!empty($response['results'])) {
			foreach ($response['results'] as $assoc) {
				if (!empty($assoc['id'])) {
					$ids[] = $assoc['id'];
				}
			}
		}
		return $ids;
	}

	// =========================================================================
	// CALLS  /crm/v3/objects/calls
	// =========================================================================

	/**
	 * Get a call from HubSpot by ID
	 *
	 * @param string $callId     HubSpot call ID
	 * @param array  $properties Properties to retrieve
	 * @return array|false Call data or false on error
	 */
	public function getCall($callId, $properties = array('hs_call_title', 'hs_call_body', 'hs_call_direction', 'hs_call_disposition', 'hs_call_duration', 'hs_call_from_number', 'hs_call_to_number', 'hs_call_status', 'hs_timestamp', 'hs_activity_type'))
	{
		$params   = array('properties' => implode(',', $properties));
		$response = $this->apiGet('/crm/v3/objects/calls/'.urlencode($callId), $params);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * List all calls from HubSpot (handles pagination automatically)
	 *
	 * @param array $properties Properties to retrieve
	 * @param int   $limit      Max results per page (max 100)
	 * @return array|false Array of call objects or false on error
	 */
	public function listCalls($properties = array('hs_call_title', 'hs_call_body', 'hs_call_direction', 'hs_call_disposition', 'hs_call_duration', 'hs_call_from_number', 'hs_call_to_number', 'hs_call_status', 'hs_timestamp', 'hs_activity_type'), $limit = 100)
	{
		$all   = array();
		$after = null;

		do {
			$params = array(
				'properties' => implode(',', $properties),
				'limit'      => $limit,
			);
			if ($after !== null) {
				$params['after'] = $after;
			}

			$response = $this->apiGet('/crm/v3/objects/calls', $params);
			if ($response === false) {
				return false;
			}

			if (!empty($response['results'])) {
				$all = array_merge($all, $response['results']);
			}

			$after = $response['paging']['next']['after'] ?? null;
		} while ($after !== null);

		return $all;
	}

	/**
	 * Create a call in HubSpot
	 *
	 * @param array $properties Call properties
	 * @param array $associations Optional associations (contacts, companies, deals)
	 * @return array|false Created call data or false on error
	 */
	public function createCall($properties, $associations = array())
	{
		$data = array('properties' => $properties);
		if (!empty($associations)) {
			$data['associations'] = $associations;
		}
		$response = $this->apiPost('/crm/v3/objects/calls', $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Update a call in HubSpot
	 *
	 * @param string $callId     HubSpot call ID
	 * @param array  $properties Properties to update
	 * @return array|false Updated call data or false on error
	 */
	public function updateCall($callId, $properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPatch('/crm/v3/objects/calls/'.urlencode($callId), $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Delete (archive) a call in HubSpot
	 *
	 * @param string $callId HubSpot call ID
	 * @return bool True on success, false on error
	 */
	public function deleteCall($callId)
	{
		return $this->apiDelete('/crm/v3/objects/calls/'.urlencode($callId));
	}

	/**
	 * Associate a call with a contact in HubSpot
	 *
	 * @param string $callId    HubSpot call ID
	 * @param string $contactId HubSpot contact ID
	 * @return bool True on success, false on error
	 */
	public function associateCallToContact($callId, $contactId)
	{
		$response = $this->apiPut(
			'/crm/v3/objects/calls/'.urlencode($callId).'/associations/contacts/'.urlencode($contactId).'/call_to_contact'
		);
		return ($response !== false);
	}

	/**
	 * Associate a call with a company in HubSpot
	 *
	 * @param string $callId    HubSpot call ID
	 * @param string $companyId HubSpot company ID
	 * @return bool True on success, false on error
	 */
	public function associateCallToCompany($callId, $companyId)
	{
		$response = $this->apiPut(
			'/crm/v3/objects/calls/'.urlencode($callId).'/associations/companies/'.urlencode($companyId).'/call_to_company'
		);
		return ($response !== false);
	}

	// =========================================================================
	// EMAILS  /crm/v3/objects/emails
	// =========================================================================

	/**
	 * Get an email engagement from HubSpot by ID
	 *
	 * @param string $emailId    HubSpot email ID
	 * @param array  $properties Properties to retrieve
	 * @return array|false Email data or false on error
	 */
	public function getEmail($emailId, $properties = array('hs_email_subject', 'hs_email_text', 'hs_email_html', 'hs_email_direction', 'hs_email_status', 'hs_email_from_email', 'hs_email_to_email', 'hs_timestamp', 'hs_activity_type'))
	{
		$params   = array('properties' => implode(',', $properties));
		$response = $this->apiGet('/crm/v3/objects/emails/'.urlencode($emailId), $params);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * List all emails from HubSpot (handles pagination automatically)
	 *
	 * @param array $properties Properties to retrieve
	 * @param int   $limit      Max results per page (max 100)
	 * @return array|false Array of email objects or false on error
	 */
	public function listEmails($properties = array('hs_email_subject', 'hs_email_text', 'hs_email_html', 'hs_email_direction', 'hs_email_status', 'hs_email_from_email', 'hs_email_to_email', 'hs_timestamp', 'hs_activity_type'), $limit = 100)
	{
		$all   = array();
		$after = null;

		do {
			$params = array(
				'properties' => implode(',', $properties),
				'limit'      => $limit,
			);
			if ($after !== null) {
				$params['after'] = $after;
			}

			$response = $this->apiGet('/crm/v3/objects/emails', $params);
			if ($response === false) {
				return false;
			}

			if (!empty($response['results'])) {
				$all = array_merge($all, $response['results']);
			}

			$after = $response['paging']['next']['after'] ?? null;
		} while ($after !== null);

		return $all;
	}

	/**
	 * Create an email engagement in HubSpot
	 *
	 * @param array $properties Email properties
	 * @param array $associations Optional associations (contacts, companies, deals)
	 * @return array|false Created email data or false on error
	 */
	public function createEmail($properties, $associations = array())
	{
		$data = array('properties' => $properties);
		if (!empty($associations)) {
			$data['associations'] = $associations;
		}
		$response = $this->apiPost('/crm/v3/objects/emails', $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Update an email engagement in HubSpot
	 *
	 * @param string $emailId    HubSpot email ID
	 * @param array  $properties Properties to update
	 * @return array|false Updated email data or false on error
	 */
	public function updateEmail($emailId, $properties)
	{
		$data     = array('properties' => $properties);
		$response = $this->apiPatch('/crm/v3/objects/emails/'.urlencode($emailId), $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	/**
	 * Delete (archive) an email engagement in HubSpot
	 *
	 * @param string $emailId HubSpot email ID
	 * @return bool True on success, false on error
	 */
	public function deleteEmail($emailId)
	{
		return $this->apiDelete('/crm/v3/objects/emails/'.urlencode($emailId));
	}

	/**
	 * Associate an email with a contact in HubSpot
	 *
	 * @param string $emailId   HubSpot email ID
	 * @param string $contactId HubSpot contact ID
	 * @return bool True on success, false on error
	 */
	public function associateEmailToContact($emailId, $contactId)
	{
		$response = $this->apiPut(
			'/crm/v3/objects/emails/'.urlencode($emailId).'/associations/contacts/'.urlencode($contactId).'/email_to_contact'
		);
		return ($response !== false);
	}

	/**
	 * Associate an email with a company in HubSpot
	 *
	 * @param string $emailId   HubSpot email ID
	 * @param string $companyId HubSpot company ID
	 * @return bool True on success, false on error
	 */
	public function associateEmailToCompany($emailId, $companyId)
	{
		$response = $this->apiPut(
			'/crm/v3/objects/emails/'.urlencode($emailId).'/associations/companies/'.urlencode($companyId).'/email_to_company'
		);
		return ($response !== false);
	}

	// =========================================================================
	// WEBHOOKS  /webhooks/v3/{appId}/subscriptions
	// =========================================================================

	/**
	 * Configure webhook subscriptions for a HubSpot app
	 * Note: HubSpot webhooks are configured per app (not per portal),
	 * and the target URL is set at app level via the developer portal.
	 * This method manages event subscriptions via the API.
	 *
	 * @param string $appId     HubSpot App ID
	 * @param string $targetUrl Webhook target URL (for reference only, set in app config)
	 * @return array|false Subscriptions data or false on error
	 */
	public function getWebhookSubscriptions($appId)
	{
		$response = $this->apiGet('/webhooks/v3/'.urlencode($appId).'/subscriptions');
		if ($response === false) {
			return false;
		}
		return $response['results'] ?? $response;
	}

	/**
	 * Create a webhook subscription
	 *
	 * @param string $appId     HubSpot App ID
	 * @param string $eventType Event type (e.g. 'contact.creation', 'company.propertyChange')
	 * @param string $propertyName Property name (required for propertyChange events)
	 * @return array|false Created subscription data or false on error
	 */
	public function createWebhookSubscription($appId, $eventType, $propertyName = '')
	{
		$data = array(
			'eventType' => $eventType,
			'active'    => true,
		);
		if ($propertyName) {
			$data['propertyName'] = $propertyName;
		}
		$response = $this->apiPost('/webhooks/v3/'.urlencode($appId).'/subscriptions', $data);
		if ($response === false) {
			return false;
		}
		return $response;
	}

	// =========================================================================
	// MAPPING DB helpers
	// =========================================================================

	/**
	 * Save a mapping between a Dolibarr object and a HubSpot ID
	 *
	 * @param string $dolibarrType Dolibarr object type ('contact', 'thirdparty', 'product')
	 * @param int    $dolibarrId   Dolibarr object ID
	 * @param string $hubspotType  HubSpot object type ('contact', 'company', 'product')
	 * @param string $hubspotId    HubSpot object ID
	 * @return bool
	 */
	public function saveMapping($dolibarrType, $dolibarrId, $hubspotType, $hubspotId)
	{
		// Try to update first
		$sql  = "UPDATE ".$this->db->prefix()."hubspot_mapping";
		$sql .= " SET hubspot_id = '".$this->db->escape($hubspotId)."'";
		$sql .= " WHERE dolibarr_type = '".$this->db->escape($dolibarrType)."'";
		$sql .= " AND dolibarr_id = ".((int) $dolibarrId);
		$sql .= " AND hubspot_type = '".$this->db->escape($hubspotType)."'";
		$sql .= " AND entity = ".((int) $this->conf->entity);

		$result = $this->db->query($sql);
		if ($result && $this->db->affected_rows($result) > 0) {
			return true;
		}

		// Insert new record
		$sql  = "INSERT INTO ".$this->db->prefix()."hubspot_mapping";
		$sql .= " (dolibarr_type, dolibarr_id, hubspot_type, hubspot_id, entity, date_creation)";
		$sql .= " VALUES (";
		$sql .= "'".$this->db->escape($dolibarrType)."',";
		$sql .= ((int) $dolibarrId).",";
		$sql .= "'".$this->db->escape($hubspotType)."',";
		$sql .= "'".$this->db->escape($hubspotId)."',";
		$sql .= ((int) $this->conf->entity).",";
		$sql .= "'".$this->db->idate(dol_now())."'";
		$sql .= ")";

		$result = $this->db->query($sql);
		if (!$result) {
			dol_syslog('HubspotApi::saveMapping error: '.$this->db->lasterror(), LOG_ERR);
			return false;
		}
		return true;
	}

	/**
	 * Get the HubSpot ID for a given Dolibarr object
	 *
	 * @param string $dolibarrType Dolibarr object type
	 * @param int    $dolibarrId   Dolibarr object ID
	 * @param string $hubspotType  HubSpot object type
	 * @return string|false HubSpot ID or false if not found
	 */
	public function getMapping($dolibarrType, $dolibarrId, $hubspotType)
	{
		$sql  = "SELECT hubspot_id FROM ".$this->db->prefix()."hubspot_mapping";
		$sql .= " WHERE dolibarr_type = '".$this->db->escape($dolibarrType)."'";
		$sql .= " AND dolibarr_id = ".((int) $dolibarrId);
		$sql .= " AND hubspot_type = '".$this->db->escape($hubspotType)."'";
		$sql .= " AND entity = ".((int) $this->conf->entity);

		$result = $this->db->query($sql);
		if ($result) {
			$obj = $this->db->fetch_object($result);
			if ($obj) {
				return $obj->hubspot_id;
			}
		}
		return false;
	}

	/**
	 * Get the Dolibarr ID for a given HubSpot ID
	 *
	 * @param string $hubspotId    HubSpot object ID
	 * @param string $dolibarrType Dolibarr object type
	 * @param string $hubspotType  HubSpot object type
	 * @return int|false Dolibarr ID or false if not found
	 */
	public function getMappingByHubspotId($hubspotId, $dolibarrType, $hubspotType)
	{
		$sql  = "SELECT dolibarr_id FROM ".$this->db->prefix()."hubspot_mapping";
		$sql .= " WHERE hubspot_id = '".$this->db->escape($hubspotId)."'";
		$sql .= " AND dolibarr_type = '".$this->db->escape($dolibarrType)."'";
		$sql .= " AND hubspot_type = '".$this->db->escape($hubspotType)."'";
		$sql .= " AND entity = ".((int) $this->conf->entity);

		$result = $this->db->query($sql);
		if ($result) {
			$obj = $this->db->fetch_object($result);
			if ($obj) {
				return (int) $obj->dolibarr_id;
			}
		}
		return false;
	}

	/**
	 * Delete a mapping
	 *
	 * @param string $dolibarrType Dolibarr object type
	 * @param int    $dolibarrId   Dolibarr object ID
	 * @param string $hubspotType  HubSpot object type
	 * @return bool
	 */
	public function deleteMapping($dolibarrType, $dolibarrId, $hubspotType)
	{
		$sql  = "DELETE FROM ".$this->db->prefix()."hubspot_mapping";
		$sql .= " WHERE dolibarr_type = '".$this->db->escape($dolibarrType)."'";
		$sql .= " AND dolibarr_id = ".((int) $dolibarrId);
		$sql .= " AND hubspot_type = '".$this->db->escape($hubspotType)."'";
		$sql .= " AND entity = ".((int) $this->conf->entity);

		$result = $this->db->query($sql);
		return ($result !== false);
	}

	// =========================================================================
	// HTTP helpers
	// =========================================================================

	/**
	 * Make a GET request to the HubSpot API
	 *
	 * @param string $endpoint API endpoint (relative)
	 * @param array  $params   Query parameters
	 * @return array|false Decoded JSON response or false on error
	 */
	private function apiGet($endpoint, $params = array())
	{
		$token = $this->getAccessToken();
		if ($token === false) {
			return false;
		}

		$url = self::API_BASE.$endpoint;
		if (!empty($params)) {
			$url .= '?'.http_build_query($params);
		}

		$response = $this->httpGet($url, $token);
		if ($response === false) {
			return false;
		}

		$json = json_decode($response, true);
		if (!is_array($json)) {
			$this->error = 'Invalid JSON response from HubSpot API';
			return false;
		}

		if (!empty($json['status']) && $json['status'] === 'error') {
			$this->error = $json['message'] ?? 'Unknown API error';
			return false;
		}

		return $json;
	}

	/**
	 * Make a POST request to the HubSpot API
	 *
	 * @param string $endpoint API endpoint (relative)
	 * @param array  $data     Request body
	 * @return array|false Decoded JSON response or false on error
	 */
	private function apiPost($endpoint, $data = array())
	{
		$token = $this->getAccessToken();
		if ($token === false) {
			return false;
		}

		$url      = self::API_BASE.$endpoint;
		$response = $this->httpPost($url, $data, true, $token);
		if ($response === false) {
			return false;
		}

		$json = json_decode($response, true);
		if (!is_array($json)) {
			$this->error = 'Invalid JSON response from HubSpot API';
			return false;
		}

		if (!empty($json['status']) && $json['status'] === 'error') {
			$this->error = $json['message'] ?? 'Unknown API error';
			return false;
		}

		return $json;
	}

	/**
	 * Make a PATCH request to the HubSpot API
	 *
	 * @param string $endpoint API endpoint (relative)
	 * @param array  $data     Request body
	 * @return array|false Decoded JSON response or false on error
	 */
	private function apiPatch($endpoint, $data = array())
	{
		$token = $this->getAccessToken();
		if ($token === false) {
			return false;
		}

		$url      = self::API_BASE.$endpoint;
		$response = $this->httpRequest('PATCH', $url, $data, $token);
		if ($response === false) {
			return false;
		}

		$json = json_decode($response, true);
		if (!is_array($json)) {
			$this->error = 'Invalid JSON response from HubSpot API';
			return false;
		}

		if (!empty($json['status']) && $json['status'] === 'error') {
			$this->error = $json['message'] ?? 'Unknown API error';
			return false;
		}

		return $json;
	}

	/**
	 * Make a PUT request to the HubSpot API (used for associations)
	 *
	 * @param string $endpoint API endpoint (relative)
	 * @param array  $data     Request body (optional)
	 * @return array|string|false Decoded JSON response, empty string (204) or false on error
	 */
	private function apiPut($endpoint, $data = null)
	{
		$token = $this->getAccessToken();
		if ($token === false) {
			return false;
		}

		$url      = self::API_BASE.$endpoint;
		$response = $this->httpRequest('PUT', $url, $data, $token);
		if ($response === false) {
			return false;
		}

		if ($response === '') {
			return ''; // 204 No Content — success
		}

		$json = json_decode($response, true);
		if (!is_array($json)) {
			return ''; // Empty or non-JSON success response
		}

		if (!empty($json['status']) && $json['status'] === 'error') {
			$this->error = $json['message'] ?? 'Unknown API error';
			return false;
		}

		return $json;
	}

	/**
	 * Make a DELETE request to the HubSpot API
	 *
	 * @param string $endpoint API endpoint (relative)
	 * @return bool True on success, false on error
	 */
	private function apiDelete($endpoint)
	{
		$token = $this->getAccessToken();
		if ($token === false) {
			return false;
		}

		$url      = self::API_BASE.$endpoint;
		$response = $this->httpRequest('DELETE', $url, null, $token);
		// HubSpot returns 204 No Content on successful delete
		return ($response !== false);
	}

	/**
	 * Perform an HTTP GET request
	 *
	 * @param string $url   URL to request
	 * @param string $token Bearer token
	 * @return string|false Response body or false on error
	 */
	private function httpGet($url, $token)
	{
		$ch = curl_init();
		curl_setopt_array($ch, array(
			CURLOPT_URL            => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => array(
				'Authorization: Bearer '.$token,
				'Accept: application/json',
			),
			CURLOPT_TIMEOUT        => 30,
		));

		$response  = curl_exec($ch);
		$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($curlError) {
			$this->error = 'cURL error: '.$curlError;
			dol_syslog('HubspotApi::httpGet cURL error: '.$curlError, LOG_ERR);
			return false;
		}

		if ($httpCode >= 400) {
			$json        = json_decode($response, true);
			$this->error = 'HTTP '.$httpCode.': '.($json['message'] ?? $response);
			dol_syslog('HubspotApi::httpGet HTTP error '.$httpCode.': '.$response, LOG_ERR);
			return false;
		}

		return $response;
	}

	/**
	 * Perform an HTTP POST request
	 *
	 * @param string      $url   URL to post to
	 * @param array       $data  POST data
	 * @param bool        $json  If true, send as JSON; if false, send as form-encoded
	 * @param string|null $token Bearer token (optional)
	 * @return string|false Response body or false on error
	 */
	private function httpPost($url, $data, $json = true, $token = null)
	{
		$ch = curl_init();

		$headers = array('Accept: application/json');
		if ($token) {
			$headers[] = 'Authorization: Bearer '.$token;
		}

		if ($json) {
			$body      = json_encode($data);
			$headers[] = 'Content-Type: application/json';
		} else {
			$body      = http_build_query($data);
			$headers[] = 'Content-Type: application/x-www-form-urlencoded';
		}

		curl_setopt_array($ch, array(
			CURLOPT_URL            => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_TIMEOUT        => 30,
		));

		$response  = curl_exec($ch);
		$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($curlError) {
			$this->error = 'cURL error: '.$curlError;
			dol_syslog('HubspotApi::httpPost cURL error: '.$curlError, LOG_ERR);
			return false;
		}

		if ($httpCode >= 400) {
			$json_resp   = json_decode($response, true);
			$this->error = 'HTTP '.$httpCode.': '.($json_resp['message'] ?? $response);
			dol_syslog('HubspotApi::httpPost HTTP error '.$httpCode.': '.$response, LOG_ERR);
			return false;
		}

		return $response;
	}

	/**
	 * Perform an HTTP request (PATCH, DELETE, etc.)
	 *
	 * @param string      $method HTTP method
	 * @param string      $url    URL to request
	 * @param array|null  $data   Request body
	 * @param string|null $token  Bearer token
	 * @return string|false Response body or false on error
	 */
	private function httpRequest($method, $url, $data = null, $token = null)
	{
		$ch = curl_init();

		$headers = array('Accept: application/json');
		if ($token) {
			$headers[] = 'Authorization: Bearer '.$token;
		}

		$curlOptions = array(
			CURLOPT_URL            => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_TIMEOUT        => 30,
		);

		if ($data !== null) {
			$body                            = json_encode($data);
			$headers[]                       = 'Content-Type: application/json';
			$curlOptions[CURLOPT_POSTFIELDS] = $body;
		}

		$curlOptions[CURLOPT_HTTPHEADER] = $headers;
		curl_setopt_array($ch, $curlOptions);

		$response  = curl_exec($ch);
		$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($curlError) {
			$this->error = 'cURL error: '.$curlError;
			dol_syslog('HubspotApi::httpRequest cURL error: '.$curlError, LOG_ERR);
			return false;
		}

		// 204 No Content (delete success) — return empty string as success
		if ($httpCode === 204) {
			return '';
		}

		if ($httpCode >= 400) {
			$json_resp   = json_decode($response, true);
			$this->error = 'HTTP '.$httpCode.': '.($json_resp['message'] ?? $response);
			dol_syslog('HubspotApi::httpRequest HTTP error '.$httpCode.': '.$response, LOG_ERR);
			return false;
		}

		return $response;
	}
}
