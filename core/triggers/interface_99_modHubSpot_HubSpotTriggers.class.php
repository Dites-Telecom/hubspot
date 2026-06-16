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
 * \file    hubspot/core/triggers/interface_99_modHubSpot_HubSpotTriggers.class.php
 * \ingroup hubspot
 * \brief   Trigger class for HubSpot synchronization (Dolibarr → HubSpot)
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

/**
 * Class of triggers for HubSpot module
 * Handles synchronization from Dolibarr to HubSpot based on sync direction config.
 */
class InterfaceHubSpotTriggers extends DolibarrTriggers
{
	/**
	 * @var DoliDB Database handler
	 */
	protected $db;

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->name        = preg_replace('/^Interface/i', '', get_class($this));
		$this->family      = 'interface';
		$this->description = 'HubSpot CRM synchronization triggers';
		$this->version     = '1.0';
		$this->picto       = 'hubspot@hubspot';
	}

	/**
	 * Trigger function
	 *
	 * @param string        $action Event action code
	 * @param CommonObject  $object Object
	 * @param User          $user   Object user
	 * @param Translate     $langs  Object langs
	 * @param Conf          $conf   Object conf
	 * @return int                  Return integer <0 if KO, 0 if no triggered ran, >0 if OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('hubspot')) {
			return 0;
		}

		// Do not push back to HubSpot if this event was triggered by an incoming webhook (anti-loop)
		if (defined('HUBSPOT_WEBHOOK_PROCESSING')) {
			return 0;
		}

		// Load API class
		if (!class_exists('HubspotApi')) {
			dol_include_once('/hubspot/class/HubspotApi.class.php');
		}

		$hubspotApi = new HubspotApi($this->db, $conf);

		dol_syslog('HubSpotTriggers::runTrigger action='.$action.' element='.(isset($object->element) ? $object->element : 'unknown'), LOG_DEBUG);

		switch ($action) {
			// =================================================================
			// CONTACTS
			// =================================================================
			case 'CONTACT_CREATE':
				return $this->onContactCreate($object, $hubspotApi);

			case 'CONTACT_MODIFY':
				return $this->onContactModify($object, $hubspotApi);

			case 'CONTACT_DELETE':
				return $this->onContactDelete($object, $hubspotApi);

			// =================================================================
			// THIRD PARTIES (Companies)
			// =================================================================
			case 'COMPANY_CREATE':
			case 'THIRDPARTY_CREATE':
				return $this->onCompanyCreate($object, $hubspotApi);

			case 'COMPANY_MODIFY':
			case 'THIRDPARTY_MODIFY':
				return $this->onCompanyModify($object, $hubspotApi);

			case 'COMPANY_DELETE':
			case 'THIRDPARTY_DELETE':
				return $this->onCompanyDelete($object, $hubspotApi);

			// =================================================================
			// PRODUCTS
			// =================================================================
			case 'PRODUCT_CREATE':
				return $this->onProductCreate($object, $hubspotApi);

			case 'PRODUCT_MODIFY':
				return $this->onProductModify($object, $hubspotApi);

			case 'PRODUCT_DELETE':
				return $this->onProductDelete($object, $hubspotApi);

			// =================================================================
			// PROJECTS
			// =================================================================
			case 'PROJECT_CREATE':
				return $this->onProjectCreate($object, $hubspotApi);

			case 'PROJECT_MODIFY':
				return $this->onProjectModify($object, $hubspotApi);

			case 'PROJECT_DELETE':
				return $this->onProjectDelete($object, $hubspotApi);

			// =================================================================
			// AGENDA / ACTIVITIES (ActionComm)
			// =================================================================
			case 'ACTION_CREATE':
				return $this->onActivityCreate($object, $hubspotApi);

			case 'ACTION_MODIFY':
				return $this->onActivityModify($object, $hubspotApi);

			case 'ACTION_DELETE':
				return $this->onActivityDelete($object, $hubspotApi);
		}

		return 0;
	}

	// =========================================================================
	// CONTACT handlers
	// =========================================================================

	/**
	 * Handle contact creation
	 *
	 * @param Contact    $object     Dolibarr contact object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onContactCreate($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_CONTACTS');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$properties = $this->contactToHubspotProperties($object);
		$result     = $hubspotApi->createContact($properties);

		if ($result && !empty($result['id'])) {
			$hubspotApi->saveMapping('contact', $object->id, 'contact', $result['id']);
			dol_syslog('HubSpotTriggers::onContactCreate contact created id='.$result['id'], LOG_INFO);
			return 1;
		} else {
			dol_syslog('HubSpotTriggers::onContactCreate failed: '.$hubspotApi->error, LOG_WARNING);
			return 0;
		}
	}

	/**
	 * Handle contact modification
	 *
	 * @param Contact    $object     Dolibarr contact object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onContactModify($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_CONTACTS');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$hubspotId = $hubspotApi->getMapping('contact', $object->id, 'contact');

		if ($hubspotId) {
			// Update existing contact
			$properties = $this->contactToHubspotProperties($object);
			$result     = $hubspotApi->updateContact($hubspotId, $properties);

			if ($result) {
				dol_syslog('HubSpotTriggers::onContactModify contact updated id='.$hubspotId, LOG_INFO);
				return 1;
			} else {
				dol_syslog('HubSpotTriggers::onContactModify failed to update: '.$hubspotApi->error, LOG_WARNING);
				return 0;
			}
		} else {
			// Contact not yet in HubSpot — create it
			$properties = $this->contactToHubspotProperties($object);
			$result     = $hubspotApi->createContact($properties);

			if ($result && !empty($result['id'])) {
				$hubspotApi->saveMapping('contact', $object->id, 'contact', $result['id']);
				dol_syslog('HubSpotTriggers::onContactModify contact created (was missing) id='.$result['id'], LOG_INFO);
				return 1;
			} else {
				dol_syslog('HubSpotTriggers::onContactModify failed to create: '.$hubspotApi->error, LOG_WARNING);
				return 0;
			}
		}
	}

	/**
	 * Handle contact deletion
	 *
	 * @param Contact    $object     Dolibarr contact object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onContactDelete($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_CONTACTS');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$hubspotId = $hubspotApi->getMapping('contact', $object->id, 'contact');
		if (!$hubspotId) {
			return 0;
		}

		$hubspotApi->deleteContact($hubspotId);
		$hubspotApi->deleteMapping('contact', $object->id, 'contact');
		dol_syslog('HubSpotTriggers::onContactDelete contact deleted id='.$hubspotId, LOG_INFO);
		return 1;
	}

	// =========================================================================
	// COMPANY (Third party) handlers
	// =========================================================================

	/**
	 * Handle third party (company) creation
	 *
	 * @param Societe    $object     Dolibarr societe object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onCompanyCreate($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_COMPANIES');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$properties = $this->companyToHubspotProperties($object);
		$result     = $hubspotApi->createCompany($properties);

		if ($result && !empty($result['id'])) {
			$hubspotApi->saveMapping('thirdparty', $object->id, 'company', $result['id']);
			dol_syslog('HubSpotTriggers::onCompanyCreate company created id='.$result['id'], LOG_INFO);
			return 1;
		} else {
			dol_syslog('HubSpotTriggers::onCompanyCreate failed: '.$hubspotApi->error, LOG_WARNING);
			return 0;
		}
	}

	/**
	 * Handle third party (company) modification
	 *
	 * @param Societe    $object     Dolibarr societe object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onCompanyModify($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_COMPANIES');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$hubspotId = $hubspotApi->getMapping('thirdparty', $object->id, 'company');

		if ($hubspotId) {
			$properties = $this->companyToHubspotProperties($object);
			$result     = $hubspotApi->updateCompany($hubspotId, $properties);

			if ($result) {
				dol_syslog('HubSpotTriggers::onCompanyModify company updated id='.$hubspotId, LOG_INFO);
				return 1;
			} else {
				dol_syslog('HubSpotTriggers::onCompanyModify failed to update: '.$hubspotApi->error, LOG_WARNING);
				return 0;
			}
		} else {
			// Not yet in HubSpot — create it
			$properties = $this->companyToHubspotProperties($object);
			$result     = $hubspotApi->createCompany($properties);

			if ($result && !empty($result['id'])) {
				$hubspotApi->saveMapping('thirdparty', $object->id, 'company', $result['id']);
				dol_syslog('HubSpotTriggers::onCompanyModify company created (was missing) id='.$result['id'], LOG_INFO);
				return 1;
			} else {
				dol_syslog('HubSpotTriggers::onCompanyModify failed to create: '.$hubspotApi->error, LOG_WARNING);
				return 0;
			}
		}
	}

	/**
	 * Handle third party (company) deletion
	 *
	 * @param Societe    $object     Dolibarr societe object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onCompanyDelete($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_COMPANIES');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$hubspotId = $hubspotApi->getMapping('thirdparty', $object->id, 'company');
		if (!$hubspotId) {
			return 0;
		}

		$hubspotApi->deleteCompany($hubspotId);
		$hubspotApi->deleteMapping('thirdparty', $object->id, 'company');
		dol_syslog('HubSpotTriggers::onCompanyDelete company deleted id='.$hubspotId, LOG_INFO);
		return 1;
	}

	// =========================================================================
	// PRODUCT handlers
	// =========================================================================

	/**
	 * Handle product creation
	 *
	 * @param Product    $object     Dolibarr product object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onProductCreate($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_PRODUCTS');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$properties = $this->productToHubspotProperties($object);
		$result     = $hubspotApi->createProduct($properties);

		if ($result && !empty($result['id'])) {
			$hubspotApi->saveMapping('product', $object->id, 'product', $result['id']);
			dol_syslog('HubSpotTriggers::onProductCreate product created id='.$result['id'], LOG_INFO);
			return 1;
		} else {
			dol_syslog('HubSpotTriggers::onProductCreate failed: '.$hubspotApi->error, LOG_WARNING);
			return 0;
		}
	}

	/**
	 * Handle product modification
	 *
	 * @param Product    $object     Dolibarr product object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onProductModify($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_PRODUCTS');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$hubspotId = $hubspotApi->getMapping('product', $object->id, 'product');

		if ($hubspotId) {
			$properties = $this->productToHubspotProperties($object);
			$result     = $hubspotApi->updateProduct($hubspotId, $properties);

			if ($result) {
				dol_syslog('HubSpotTriggers::onProductModify product updated id='.$hubspotId, LOG_INFO);
				return 1;
			} else {
				dol_syslog('HubSpotTriggers::onProductModify failed to update: '.$hubspotApi->error, LOG_WARNING);
				return 0;
			}
		} else {
			// Not yet in HubSpot — create it
			$properties = $this->productToHubspotProperties($object);
			$result     = $hubspotApi->createProduct($properties);

			if ($result && !empty($result['id'])) {
				$hubspotApi->saveMapping('product', $object->id, 'product', $result['id']);
				dol_syslog('HubSpotTriggers::onProductModify product created (was missing) id='.$result['id'], LOG_INFO);
				return 1;
			} else {
				dol_syslog('HubSpotTriggers::onProductModify failed to create: '.$hubspotApi->error, LOG_WARNING);
				return 0;
			}
		}
	}

	/**
	 * Handle product deletion
	 *
	 * @param Product    $object     Dolibarr product object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onProductDelete($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_PRODUCTS');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$hubspotId = $hubspotApi->getMapping('product', $object->id, 'product');
		if (!$hubspotId) {
			return 0;
		}

		$hubspotApi->deleteProduct($hubspotId);
		$hubspotApi->deleteMapping('product', $object->id, 'product');
		dol_syslog('HubSpotTriggers::onProductDelete product deleted id='.$hubspotId, LOG_INFO);
		return 1;
	}

	// =========================================================================
	// PROJECT handlers
	// =========================================================================

	/**
	 * Handle project creation → create deal in HubSpot
	 *
	 * @param Project    $object     Dolibarr project object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onProjectCreate($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_PROJECTS');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$properties = $this->projectToHubspotProperties($object);
		$result     = $hubspotApi->createDeal($properties);

		if ($result && !empty($result['id'])) {
			$hubspotApi->saveMapping('project', $object->id, 'deal', $result['id']);
			dol_syslog('HubSpotTriggers::onProjectCreate deal created id='.$result['id'], LOG_INFO);
			return 1;
		} else {
			dol_syslog('HubSpotTriggers::onProjectCreate failed: '.$hubspotApi->error, LOG_WARNING);
			return 0;
		}
	}

	/**
	 * Handle project modification → update deal in HubSpot
	 *
	 * @param Project    $object     Dolibarr project object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onProjectModify($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_PROJECTS');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$hubspotId = $hubspotApi->getMapping('project', $object->id, 'deal');

		if ($hubspotId) {
			$properties = $this->projectToHubspotProperties($object);
			$result     = $hubspotApi->updateDeal($hubspotId, $properties);

			if ($result) {
				dol_syslog('HubSpotTriggers::onProjectModify deal updated id='.$hubspotId, LOG_INFO);
				return 1;
			} else {
				dol_syslog('HubSpotTriggers::onProjectModify failed to update: '.$hubspotApi->error, LOG_WARNING);
				return 0;
			}
		} else {
			// Not yet in HubSpot — create it
			$properties = $this->projectToHubspotProperties($object);
			$result     = $hubspotApi->createDeal($properties);

			if ($result && !empty($result['id'])) {
				$hubspotApi->saveMapping('project', $object->id, 'deal', $result['id']);
				dol_syslog('HubSpotTriggers::onProjectModify deal created (was missing) id='.$result['id'], LOG_INFO);
				return 1;
			} else {
				dol_syslog('HubSpotTriggers::onProjectModify failed to create: '.$hubspotApi->error, LOG_WARNING);
				return 0;
			}
		}
	}

	/**
	 * Handle project deletion → delete deal in HubSpot
	 *
	 * @param Project    $object     Dolibarr project object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onProjectDelete($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_PROJECTS');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		$hubspotId = $hubspotApi->getMapping('project', $object->id, 'deal');
		if (!$hubspotId) {
			return 0;
		}

		$hubspotApi->deleteDeal($hubspotId);
		$hubspotApi->deleteMapping('project', $object->id, 'deal');
		dol_syslog('HubSpotTriggers::onProjectDelete deal deleted id='.$hubspotId, LOG_INFO);
		return 1;
	}

	// =========================================================================
	// ACTIVITY (ActionComm) handlers
	// =========================================================================

	/**
	 * Detect the HubSpot activity type from a Dolibarr ActionComm type_code.
	 *
	 * Mapping:
	 *   AC_TEL  → 'call'    (Appel téléphonique)
	 *   AC_EMAIL → 'email'  (Email)
	 *   others  → 'meeting' (Rendez-vous / par défaut)
	 *
	 * @param ActionComm $object Dolibarr ActionComm object
	 * @return string 'call' | 'email' | 'meeting'
	 */
	private function getHubspotActivityType($object)
	{
		$typeCode = !empty($object->type_code) ? strtoupper($object->type_code) : '';
		if ($typeCode === 'AC_TEL') {
			return 'call';
		}
		if ($typeCode === 'AC_EMAIL') {
			return 'email';
		}
		return 'meeting';
	}

	/**
	 * Handle activity (agenda event) creation → create meeting/call/email in HubSpot
	 *
	 * @param ActionComm $object     Dolibarr ActionComm object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onActivityCreate($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		// Only sync events linked to a contact or a company
		if (empty($object->contact_id) && empty($object->socid)) {
			return 0;
		}

		$hsType = $this->getHubspotActivityType($object);

		if ($hsType === 'call') {
			$properties = $this->activityToCallProperties($object);
			$result     = $hubspotApi->createCall($properties);
			$mappingKey = 'call';
		} elseif ($hsType === 'email') {
			$properties = $this->activityToEmailProperties($object);
			$result     = $hubspotApi->createEmail($properties);
			$mappingKey = 'email';
		} else {
			$properties = $this->activityToMeetingProperties($object);
			$result     = $hubspotApi->createMeeting($properties);
			$mappingKey = 'meeting';
		}

		if ($result && !empty($result['id'])) {
			$hubspotApi->saveMapping('action', $object->id, $mappingKey, $result['id']);
			dol_syslog('HubSpotTriggers::onActivityCreate '.$mappingKey.' created id='.$result['id'], LOG_INFO);

			// Associate with HubSpot contact if mapped
			if (!empty($object->contact_id)) {
				$hsContactId = $hubspotApi->getMapping('contact', $object->contact_id, 'contact');
				if ($hsContactId) {
					if ($hsType === 'call') {
						$hubspotApi->associateCallToContact($result['id'], $hsContactId);
					} elseif ($hsType === 'email') {
						$hubspotApi->associateEmailToContact($result['id'], $hsContactId);
					} else {
						$hubspotApi->associateMeetingToContact($result['id'], $hsContactId);
					}
				}
			}

			// Associate with HubSpot company if mapped
			if (!empty($object->socid)) {
				$hsCompanyId = $hubspotApi->getMapping('thirdparty', $object->socid, 'company');
				if ($hsCompanyId) {
					if ($hsType === 'call') {
						$hubspotApi->associateCallToCompany($result['id'], $hsCompanyId);
					} elseif ($hsType === 'email') {
						$hubspotApi->associateEmailToCompany($result['id'], $hsCompanyId);
					} else {
						$hubspotApi->associateMeetingToCompany($result['id'], $hsCompanyId);
					}
				}
			}

			return 1;
		} else {
			dol_syslog('HubSpotTriggers::onActivityCreate '.$hsType.' failed: '.$hubspotApi->error, LOG_WARNING);
			return 0;
		}
	}

	/**
	 * Handle activity (agenda event) modification → update meeting/call/email in HubSpot
	 *
	 * @param ActionComm $object     Dolibarr ActionComm object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onActivityModify($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		if (empty($object->contact_id) && empty($object->socid)) {
			return 0;
		}

		$hsType = $this->getHubspotActivityType($object);

		// Try to find existing mapping (check all 3 types)
		$hubspotId  = false;
		$mappingKey = $hsType;

		if ($hsType === 'call') {
			$hubspotId = $hubspotApi->getMapping('action', $object->id, 'call');
		} elseif ($hsType === 'email') {
			$hubspotId = $hubspotApi->getMapping('action', $object->id, 'email');
		} else {
			$hubspotId = $hubspotApi->getMapping('action', $object->id, 'meeting');
		}

		if ($hubspotId) {
			if ($hsType === 'call') {
				$properties = $this->activityToCallProperties($object);
				$result     = $hubspotApi->updateCall($hubspotId, $properties);
			} elseif ($hsType === 'email') {
				$properties = $this->activityToEmailProperties($object);
				$result     = $hubspotApi->updateEmail($hubspotId, $properties);
			} else {
				$properties = $this->activityToMeetingProperties($object);
				$result     = $hubspotApi->updateMeeting($hubspotId, $properties);
			}

			if ($result) {
				dol_syslog('HubSpotTriggers::onActivityModify '.$hsType.' updated id='.$hubspotId, LOG_INFO);
				return 1;
			} else {
				dol_syslog('HubSpotTriggers::onActivityModify failed to update '.$hsType.': '.$hubspotApi->error, LOG_WARNING);
				return 0;
			}
		} else {
			// Not yet in HubSpot — create it
			return $this->onActivityCreate($object, $hubspotApi);
		}
	}

	/**
	 * Handle activity (agenda event) deletion → delete meeting/call/email in HubSpot
	 *
	 * @param ActionComm $object     Dolibarr ActionComm object
	 * @param HubspotApi $hubspotApi HubSpot API instance
	 * @return int
	 */
	private function onActivityDelete($object, HubspotApi $hubspotApi)
	{
		$syncMode = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES');
		if (empty($syncMode) || $syncMode === '0' || $syncMode === 'todolibarr') {
			return 0;
		}

		// Try to find the mapping — check all 3 HubSpot types
		foreach (array('meeting', 'call', 'email') as $hsType) {
			$hubspotId = $hubspotApi->getMapping('action', $object->id, $hsType);
			if ($hubspotId) {
				if ($hsType === 'call') {
					$hubspotApi->deleteCall($hubspotId);
				} elseif ($hsType === 'email') {
					$hubspotApi->deleteEmail($hubspotId);
				} else {
					$hubspotApi->deleteMeeting($hubspotId);
				}
				$hubspotApi->deleteMapping('action', $object->id, $hsType);
				dol_syslog('HubSpotTriggers::onActivityDelete '.$hsType.' deleted id='.$hubspotId, LOG_INFO);
				return 1;
			}
		}

		return 0;
	}

	// =========================================================================
	// Property mapping helpers
	// =========================================================================

	/**
	 * Convert a Dolibarr contact to HubSpot contact properties
	 *
	 * @param Contact $contact Dolibarr contact object
	 * @return array HubSpot properties array
	 */
	private function contactToHubspotProperties($contact)
	{
		$properties = array(
			'firstname' => $contact->firstname ?? '',
			'lastname'  => $contact->lastname ?? $contact->name ?? '',
		);

		if (!empty($contact->email)) {
			$properties['email'] = $contact->email;
		}
		if (!empty($contact->phone_pro)) {
			$properties['phone'] = $contact->phone_pro;
		} elseif (!empty($contact->phone_mobile)) {
			$properties['phone'] = $contact->phone_mobile;
		}
		if (!empty($contact->poste)) {
			$properties['jobtitle'] = $contact->poste;
		}

		return $properties;
	}

	/**
	 * Convert a Dolibarr societe (third party) to HubSpot company properties
	 *
	 * @param Societe $societe Dolibarr societe object
	 * @return array HubSpot properties array
	 */
	private function companyToHubspotProperties($societe)
	{
		$properties = array(
			'name' => $societe->name ?? $societe->nom ?? '',
		);

		if (!empty($societe->phone)) {
			$properties['phone'] = $societe->phone;
		}
		if (!empty($societe->address)) {
			$properties['address'] = $societe->address;
		}
		if (!empty($societe->town)) {
			$properties['city'] = $societe->town;
		}
		if (!empty($societe->zip)) {
			$properties['zip'] = $societe->zip;
		}
		if (!empty($societe->country)) {
			$properties['country'] = $societe->country;
		}
		if (!empty($societe->url)) {
			$properties['website'] = $societe->url;
		}

		return $properties;
	}

	/**
	 * Convert a Dolibarr product to HubSpot product properties
	 *
	 * @param Product $product Dolibarr product object
	 * @return array HubSpot properties array
	 */
	private function productToHubspotProperties($product)
	{
		$properties = array(
			'name' => $product->label ?? $product->ref ?? '',
		);

		if (!empty($product->description)) {
			$properties['description'] = $product->description;
		}
		if (isset($product->price)) {
			$properties['price'] = (string) $product->price;
		}
		if (!empty($product->ref)) {
			$properties['hs_sku'] = $product->ref;
		}

		return $properties;
	}

	/**
	 * Convert a Dolibarr project to HubSpot deal properties
	 *
	 * @param Project $project Dolibarr project object
	 * @return array HubSpot deal properties array
	 */
	private function projectToHubspotProperties($project)
	{
		$properties = array(
			'dealname' => $project->title ?? $project->ref ?? '',
		);

		if (!empty($project->description)) {
			$properties['description'] = $project->description;
		}
		if (!empty($project->budget_amount)) {
			$properties['amount'] = (string) $project->budget_amount;
		}
		if (!empty($project->date_end)) {
			// HubSpot expects timestamp in milliseconds for closedate
			$properties['closedate'] = (string) ($project->date_end * 1000);
		}
		// Map Dolibarr project status to HubSpot deal stage
		$statusMap = array(
			0 => 'appointmentscheduled', // Draft
			1 => 'qualifiedtobuy',       // Open
			2 => 'closedwon',            // Closed
		);
		$status = (int) ($project->statut ?? 0);
		$properties['dealstage'] = $statusMap[$status] ?? 'appointmentscheduled';

		return $properties;
	}

	/**
	 * Convert a Dolibarr ActionComm (rendez-vous) to HubSpot meeting properties
	 *
	 * HubSpot meeting key fields:
	 *   hs_meeting_title       : string  - Meeting title
	 *   hs_meeting_body        : string  - Meeting description / notes
	 *   hs_meeting_start_time  : number  - Unix timestamp in milliseconds
	 *   hs_meeting_end_time    : number  - Unix timestamp in milliseconds
	 *   hs_meeting_location    : string  - Location
	 *   hs_meeting_outcome     : string  - SCHEDULED | COMPLETED | RESCHEDULED | NO_SHOW | CANCELLED
	 *   hs_activity_type       : string  - Meeting type label
	 *
	 * @param ActionComm $action Dolibarr ActionComm object
	 * @return array HubSpot meeting properties array
	 */
	private function activityToMeetingProperties($action)
	{
		$title      = !empty($action->label) ? $action->label : (!empty($action->type_label) ? $action->type_label : 'Meeting');
		$properties = array(
			'hs_meeting_title' => $title,
		);

		// Description / notes
		if (!empty($action->note)) {
			$properties['hs_meeting_body'] = $action->note;
		} elseif (!empty($action->note_private)) {
			$properties['hs_meeting_body'] = $action->note_private;
		}

		// Start time (datep) → milliseconds
		if (!empty($action->datep)) {
			$properties['hs_meeting_start_time'] = (string) ($action->datep * 1000);
		}

		// End time (datef) → milliseconds; fallback to datep + 1h
		if (!empty($action->datef)) {
			$properties['hs_meeting_end_time'] = (string) ($action->datef * 1000);
		} elseif (!empty($action->datep)) {
			$properties['hs_meeting_end_time'] = (string) (($action->datep + 3600) * 1000);
		}

		// Location
		if (!empty($action->location)) {
			$properties['hs_meeting_location'] = $action->location;
		}

		// Outcome based on percentage completion
		$pct = isset($action->percentage) ? (int) $action->percentage : -1;
		if ($pct === 100) {
			$properties['hs_meeting_outcome'] = 'COMPLETED';
		} else {
			$properties['hs_meeting_outcome'] = 'SCHEDULED';
		}

		// Activity type label
		if (!empty($action->type_label)) {
			$properties['hs_activity_type'] = $action->type_label;
		} elseif (!empty($action->type_code)) {
			$properties['hs_activity_type'] = $action->type_code;
		}

		return $properties;
	}

	/**
	 * Convert a Dolibarr ActionComm (appel téléphonique, type AC_TEL) to HubSpot call properties
	 *
	 * HubSpot call key fields:
	 *   hs_call_title       : string  - Call title / subject
	 *   hs_call_body        : string  - Call description / notes
	 *   hs_call_direction   : string  - INBOUND | OUTBOUND
	 *   hs_call_duration    : number  - Duration in milliseconds
	 *   hs_call_from_number : string  - Caller phone number
	 *   hs_call_to_number   : string  - Called phone number
	 *   hs_call_status      : string  - COMPLETED | CANCELED | NO_ANSWER | BUSY | FAILED
	 *   hs_timestamp        : number  - Unix timestamp in milliseconds
	 *   hs_activity_type    : string  - Activity type label
	 *
	 * @param ActionComm $action Dolibarr ActionComm object
	 * @return array HubSpot call properties array
	 */
	private function activityToCallProperties($action)
	{
		$title      = !empty($action->label) ? $action->label : (!empty($action->type_label) ? $action->type_label : 'Call');
		$properties = array(
			'hs_call_title' => $title,
		);

		// Description / notes
		if (!empty($action->note)) {
			$properties['hs_call_body'] = $action->note;
		} elseif (!empty($action->note_private)) {
			$properties['hs_call_body'] = $action->note_private;
		}

		// Timestamp (datep) → milliseconds
		if (!empty($action->datep)) {
			$properties['hs_timestamp'] = (string) ($action->datep * 1000);
		}

		// Duration: datef - datep in milliseconds
		if (!empty($action->datef) && !empty($action->datep) && $action->datef > $action->datep) {
			$properties['hs_call_duration'] = (string) (($action->datef - $action->datep) * 1000);
		}

		// Phone numbers from linked contact/societe (if available on the object)
		if (!empty($action->phone_pro)) {
			$properties['hs_call_to_number'] = $action->phone_pro;
		} elseif (!empty($action->phone_mobile)) {
			$properties['hs_call_to_number'] = $action->phone_mobile;
		}

		// Call status based on percentage completion
		$pct = isset($action->percentage) ? (int) $action->percentage : -1;
		if ($pct === 100) {
			$properties['hs_call_status'] = 'COMPLETED';
		} elseif ($pct === -1) {
			$properties['hs_call_status'] = 'CANCELED';
		} else {
			$properties['hs_call_status'] = 'COMPLETED';
		}

		// Direction: default OUTBOUND
		$properties['hs_call_direction'] = 'OUTBOUND';

		// Activity type label
		if (!empty($action->type_label)) {
			$properties['hs_activity_type'] = $action->type_label;
		} elseif (!empty($action->type_code)) {
			$properties['hs_activity_type'] = $action->type_code;
		}

		return $properties;
	}

	/**
	 * Convert a Dolibarr ActionComm (email, type AC_EMAIL) to HubSpot email engagement properties
	 *
	 * HubSpot email key fields:
	 *   hs_email_subject     : string  - Email subject
	 *   hs_email_text        : string  - Plain text body
	 *   hs_email_direction   : string  - EMAIL | INCOMING_EMAIL | FORWARDED_EMAIL
	 *   hs_email_status      : string  - BOUNCED | FAILED | SCHEDULED | SENDING | SENT
	 *   hs_email_from_email  : string  - Sender email address
	 *   hs_email_to_email    : string  - Recipient email address
	 *   hs_timestamp         : number  - Unix timestamp in milliseconds
	 *   hs_activity_type     : string  - Activity type label
	 *
	 * @param ActionComm $action Dolibarr ActionComm object
	 * @return array HubSpot email properties array
	 */
	private function activityToEmailProperties($action)
	{
		$subject    = !empty($action->label) ? $action->label : (!empty($action->type_label) ? $action->type_label : 'Email');
		$properties = array(
			'hs_email_subject' => $subject,
		);

		// Email body / notes
		if (!empty($action->note)) {
			$properties['hs_email_text'] = $action->note;
		} elseif (!empty($action->note_private)) {
			$properties['hs_email_text'] = $action->note_private;
		}

		// Timestamp (datep) → milliseconds
		if (!empty($action->datep)) {
			$properties['hs_timestamp'] = (string) ($action->datep * 1000);
		}

		// Email addresses
		if (!empty($action->email_from)) {
			$properties['hs_email_from_email'] = $action->email_from;
		}
		if (!empty($action->email_msgid)) {
			// email_msgid is not to/from, but try to get recipient from linked contact
			// This will be enriched when possible
		}

		// Direction: default outbound (sent email)
		$properties['hs_email_direction'] = 'EMAIL';

		// Status based on percentage completion
		$pct = isset($action->percentage) ? (int) $action->percentage : -1;
		if ($pct === 100) {
			$properties['hs_email_status'] = 'SENT';
		} elseif ($pct === -1) {
			$properties['hs_email_status'] = 'FAILED';
		} else {
			$properties['hs_email_status'] = 'SENT';
		}

		// Activity type label
		if (!empty($action->type_label)) {
			$properties['hs_activity_type'] = $action->type_label;
		} elseif (!empty($action->type_code)) {
			$properties['hs_activity_type'] = $action->type_code;
		}

		return $properties;
	}
}
