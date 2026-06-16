<?php
/* Copyright (C) 2004-2017  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2024       Frédéric France         <frederic.france@free.fr>
 * Copyright (C) 2026		SuperAdmin					<bonnet@dites.team>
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
 * \file    hubspot/admin/setup.php
 * \ingroup hubspot
 * \brief   HubSpot setup page.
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
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

// Libraries
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once '../lib/hubspot.lib.php';
dol_include_once('/hubspot/class/HubspotApi.class.php');

/**
 * @var Conf        $conf
 * @var DoliDB      $db
 * @var HookManager $hookmanager
 * @var Translate   $langs
 * @var User        $user
 */

// Translations
$langs->loadLangs(array('admin', 'hubspot@hubspot'));

// Initialize hooks
$hookmanager->initHooks(array('hubspotsetup', 'globalsetup'));

// Parameters
$action     = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');

$error = 0;

// Access control
if (!$user->admin) {
	accessforbidden();
}

// Build OAuth callback URL and webhook URL
global $dolibarr_main_url_root;
$urlwithouturlroot = preg_replace('/'.preg_quote(DOL_URL_ROOT, '/').'$/i', '', trim($dolibarr_main_url_root));
$urlwithroot       = $urlwithouturlroot.DOL_URL_ROOT;
$oauthCallbackUrl  = $urlwithroot.'/custom/hubspot/core/oauth/hubspot_oauthcallback.php';
$webhookUrl        = $urlwithroot.'/custom/hubspot/hubspot_webhook_handler.php';

// Early connection check
$isConnected = !empty(getDolGlobalString('HUBSPOT_REFRESH_TOKEN'));

/*
 * Actions
 */

if ($action === 'save_credentials') {
	$clientId     = GETPOST('HUBSPOT_CLIENTID', 'alpha');
	$clientSecret = GETPOST('HUBSPOT_CLIENTSECRET', 'alpha');

	if (empty($clientId)) {
		setEventMessages($langs->trans('HubSpotClientIdMissing'), null, 'errors');
		$error++;
	}
	if (empty($clientSecret)) {
		setEventMessages($langs->trans('HubSpotClientSecretMissing'), null, 'errors');
		$error++;
	}

	if (!$error) {
		dolibarr_set_const($db, 'HUBSPOT_CLIENTID', $clientId, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'HUBSPOT_CLIENTSECRET', $clientSecret, 'chaine', 0, '', $conf->entity);
		setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
	}
	$action = 'edit';
}

if ($action === 'save_sync_settings') {
	$syncContacts   = GETPOST('HUBSPOT_SYNC_CONTACTS', 'alpha');
	$syncCompanies  = GETPOST('HUBSPOT_SYNC_COMPANIES', 'alpha');
	$syncProducts   = GETPOST('HUBSPOT_SYNC_PRODUCTS', 'alpha');
	$syncProjects   = GETPOST('HUBSPOT_SYNC_PROJECTS', 'alpha');
	$syncActivities = GETPOST('HUBSPOT_SYNC_ACTIVITIES', 'alpha');
	$syncKey        = GETPOST('HUBSPOT_SYNCKEY', 'alpha');

	$validModes = array('0', 'tohubspot', 'todolibarr', 'bidirectional');

	if (!in_array($syncContacts, $validModes)) {
		$syncContacts = '0';
	}
	if (!in_array($syncCompanies, $validModes)) {
		$syncCompanies = '0';
	}
	if (!in_array($syncProducts, $validModes)) {
		$syncProducts = '0';
	}
	if (!in_array($syncProjects, $validModes)) {
		$syncProjects = '0';
	}
	if (!in_array($syncActivities, $validModes)) {
		$syncActivities = '0';
	}

	dolibarr_set_const($db, 'HUBSPOT_SYNC_CONTACTS', $syncContacts, 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'HUBSPOT_SYNC_COMPANIES', $syncCompanies, 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'HUBSPOT_SYNC_PRODUCTS', $syncProducts, 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'HUBSPOT_SYNC_PROJECTS', $syncProjects, 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'HUBSPOT_SYNC_ACTIVITIES', $syncActivities, 'chaine', 0, '', $conf->entity);

	if (!empty($syncKey)) {
		dolibarr_set_const($db, 'HUBSPOT_SYNCKEY', $syncKey, 'chaine', 0, '', $conf->entity);
	}

	setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
	$action = 'edit';
}

if ($action === 'disconnect') {
	dolibarr_del_const($db, 'HUBSPOT_ACCESS_TOKEN', $conf->entity);
	dolibarr_del_const($db, 'HUBSPOT_REFRESH_TOKEN', $conf->entity);
	dolibarr_del_const($db, 'HUBSPOT_ACCESS_TOKEN_EXPIRY', $conf->entity);
	setEventMessages($langs->trans('HubSpotDisconnected'), null, 'mesgs');
	$isConnected = false;
	$action      = 'edit';
}

if ($action === 'sync_to_hubspot') {
	if (!$isConnected) {
		setEventMessages($langs->trans('HubSpotNotConnected'), null, 'errors');
	} else {
		// Prevent HubSpot triggers from firing in cascade during manual sync
		if (!defined('HUBSPOT_WEBHOOK_PROCESSING')) {
			define('HUBSPOT_WEBHOOK_PROCESSING', 1);
		}

		$hubspotApi = new HubspotApi($db, $conf);

		$contactsCreated  = 0;
		$contactsUpdated  = 0;
		$contactsErrors   = 0;
		$companiesCreated = 0;
		$companiesUpdated = 0;
		$companiesErrors  = 0;
		$productsCreated  = 0;
		$productsUpdated  = 0;
		$productsErrors   = 0;

		// --- Sync contacts Dolibarr → HubSpot ---
		$syncContacts = getDolGlobalString('HUBSPOT_SYNC_CONTACTS');
		if ($syncContacts === 'tohubspot' || $syncContacts === 'bidirectional') {
			require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
			$sql    = "SELECT rowid FROM ".$db->prefix()."socpeople WHERE entity = ".((int) $conf->entity);
			$resql  = $db->query($sql);
			if ($resql) {
				while ($obj = $db->fetch_object($resql)) {
					$contact = new Contact($db);
					if ($contact->fetch($obj->rowid) < 0) {
						$contactsErrors++;
						continue;
					}
					$props = array(
						'firstname' => $contact->firstname ?? '',
						'lastname'  => $contact->lastname ?? '',
					);
					if (!empty($contact->email)) {
						$props['email'] = $contact->email;
					}
					if (!empty($contact->phone_pro)) {
						$props['phone'] = $contact->phone_pro;
					} elseif (!empty($contact->phone_mobile)) {
						$props['phone'] = $contact->phone_mobile;
					}
					if (!empty($contact->poste)) {
						$props['jobtitle'] = $contact->poste;
					}

					$hubspotId = $hubspotApi->getMapping('contact', $contact->id, 'contact');
					if ($hubspotId) {
						$res = $hubspotApi->updateContact($hubspotId, $props);
						if ($res) {
							$contactsUpdated++;
						} else {
							$contactsErrors++;
						}
					} else {
						$res = $hubspotApi->createContact($props);
						if ($res && !empty($res['id'])) {
							$hubspotApi->saveMapping('contact', $contact->id, 'contact', $res['id']);
							$contactsCreated++;
						} else {
							$contactsErrors++;
						}
					}
				}
				$db->free($resql);
			}
		}

		// --- Sync contacts HubSpot → Dolibarr ---
		if ($syncContacts === 'todolibarr' || $syncContacts === 'bidirectional') {
			require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
			$hsContacts = $hubspotApi->listContacts();
			if ($hsContacts === false) {
				$contactsErrors++;
				setEventMessages($langs->trans('HubSpotSyncErrorContacts').': '.$hubspotApi->error, null, 'errors');
			} else {
				foreach ($hsContacts as $hsContact) {
					$hsId    = $hsContact['id'];
					$hsProps = $hsContact['properties'] ?? array();

					// Resolve linked Dolibarr thirdparty from HubSpot associations
					$socid = 0;
					$hsCompanyIds = $hubspotApi->getContactAssociatedCompanies($hsId);
					if (!empty($hsCompanyIds)) {
						// Use the first associated company
						$doliSocId = $hubspotApi->getMappingByHubspotId($hsCompanyIds[0], 'thirdparty', 'company');
						if ($doliSocId) {
							$socid = $doliSocId;
						}
					}

					$doliId = $hubspotApi->getMappingByHubspotId($hsId, 'contact', 'contact');
					if ($doliId) {
						// Contact already exists → update
						$contact = new Contact($db);
						if ($contact->fetch($doliId) > 0) {
							$contact->firstname = $hsProps['firstname'] ?? $contact->firstname;
							$contact->lastname  = $hsProps['lastname']  ?? $contact->lastname;
							if (!empty($hsProps['email'])) {
								$contact->email = $hsProps['email'];
							}
							if (!empty($hsProps['phone'])) {
								$contact->phone_pro = $hsProps['phone'];
							}
							if (!empty($hsProps['jobtitle'])) {
								$contact->poste = $hsProps['jobtitle'];
							}
							// Update thirdparty link if found and not already set
							if ($socid > 0 && empty($contact->socid)) {
								$contact->socid = $socid;
							}
							if ($contact->update($contact->id, $user) >= 0) {
								$contactsUpdated++;
							} else {
								$contactsErrors++;
							}
						}
					} else {
						// New contact → create in Dolibarr
						$contact            = new Contact($db);
						$contact->entity    = $conf->entity;
						$contact->firstname = $hsProps['firstname'] ?? '';
						$contact->lastname  = $hsProps['lastname']  ?? '';
						if (!empty($hsProps['email'])) {
							$contact->email = $hsProps['email'];
						}
						if (!empty($hsProps['phone'])) {
							$contact->phone_pro = $hsProps['phone'];
						}
						if (!empty($hsProps['jobtitle'])) {
							$contact->poste = $hsProps['jobtitle'];
						}
						// Link to thirdparty if found
						if ($socid > 0) {
							$contact->socid = $socid;
						}
						$newId = $contact->create($user);
						if ($newId > 0) {
							$hubspotApi->saveMapping('contact', $newId, 'contact', $hsId);
							$contactsCreated++;
						} else {
							$contactsErrors++;
						}
					}
				}
			}
		}

		// --- Sync companies (third parties) Dolibarr → HubSpot ---
		$syncCompanies = getDolGlobalString('HUBSPOT_SYNC_COMPANIES');
		if ($syncCompanies === 'tohubspot' || $syncCompanies === 'bidirectional') {
			require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
			$sql   = "SELECT rowid FROM ".$db->prefix()."societe WHERE entity = ".((int) $conf->entity);
			$resql = $db->query($sql);
			if ($resql) {
				while ($obj = $db->fetch_object($resql)) {
					$societe = new Societe($db);
					if ($societe->fetch($obj->rowid) < 0) {
						$companiesErrors++;
						continue;
					}
					$props = array('name' => $societe->name ?? '');
					if (!empty($societe->phone)) {
						$props['phone'] = $societe->phone;
					}
					if (!empty($societe->address)) {
						$props['address'] = $societe->address;
					}
					if (!empty($societe->town)) {
						$props['city'] = $societe->town;
					}
					if (!empty($societe->zip)) {
						$props['zip'] = $societe->zip;
					}
					if (!empty($societe->url)) {
						$props['website'] = $societe->url;
					}

					$hubspotId = $hubspotApi->getMapping('thirdparty', $societe->id, 'company');
					if ($hubspotId) {
						$res = $hubspotApi->updateCompany($hubspotId, $props);
						if ($res) {
							$companiesUpdated++;
						} else {
							$companiesErrors++;
						}
					} else {
						$res = $hubspotApi->createCompany($props);
						if ($res && !empty($res['id'])) {
							$hubspotApi->saveMapping('thirdparty', $societe->id, 'company', $res['id']);
							$companiesCreated++;
						} else {
							$companiesErrors++;
						}
					}
				}
				$db->free($resql);
			}
		}

		// --- Sync companies HubSpot → Dolibarr ---
		if ($syncCompanies === 'todolibarr' || $syncCompanies === 'bidirectional') {
			require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
			$hsCompanies = $hubspotApi->listCompanies();
			if ($hsCompanies === false) {
				$companiesErrors++;
				setEventMessages($langs->trans('HubSpotSyncErrorCompanies').': '.$hubspotApi->error, null, 'errors');
			} else {
				foreach ($hsCompanies as $hsCompany) {
					$hsId    = $hsCompany['id'];
					$hsProps = $hsCompany['properties'] ?? array();

					$doliId = $hubspotApi->getMappingByHubspotId($hsId, 'thirdparty', 'company');
					if ($doliId) {
						// Company already exists → update
						$societe = new Societe($db);
						if ($societe->fetch($doliId) > 0) {
							if (!empty($hsProps['name'])) {
								$societe->name = $hsProps['name'];
							}
							if (!empty($hsProps['phone'])) {
								$societe->phone = $hsProps['phone'];
							}
							if (!empty($hsProps['address'])) {
								$societe->address = $hsProps['address'];
							}
							if (!empty($hsProps['city'])) {
								$societe->town = $hsProps['city'];
							}
							if (!empty($hsProps['zip'])) {
								$societe->zip = $hsProps['zip'];
							}
							if (!empty($hsProps['website'])) {
								$societe->url = $hsProps['website'];
							}
							if ($societe->update($societe->id, $user) >= 0) {
								$companiesUpdated++;
							} else {
								$companiesErrors++;
							}
						}
					} else {
						// New company → create in Dolibarr
						$societe          = new Societe($db);
						$societe->entity  = $conf->entity;
						$societe->name    = $hsProps['name'] ?? '';
						if (!empty($hsProps['phone'])) {
							$societe->phone = $hsProps['phone'];
						}
						if (!empty($hsProps['address'])) {
							$societe->address = $hsProps['address'];
						}
						if (!empty($hsProps['city'])) {
							$societe->town = $hsProps['city'];
						}
						if (!empty($hsProps['zip'])) {
							$societe->zip = $hsProps['zip'];
						}
						if (!empty($hsProps['website'])) {
							$societe->url = $hsProps['website'];
						}
						$newId = $societe->create($user);
						if ($newId > 0) {
							$hubspotApi->saveMapping('thirdparty', $newId, 'company', $hsId);
							$companiesCreated++;
						} else {
							$companiesErrors++;
						}
					}
				}
			}
		}

		// --- Sync products ---
		$syncProducts = getDolGlobalString('HUBSPOT_SYNC_PRODUCTS');
		if ($syncProducts === 'tohubspot' || $syncProducts === 'bidirectional') {
			require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
			$sql   = "SELECT rowid FROM ".$db->prefix()."product WHERE entity = ".((int) $conf->entity);
			$resql = $db->query($sql);
			if ($resql) {
				while ($obj = $db->fetch_object($resql)) {
					$product = new Product($db);
					if ($product->fetch($obj->rowid) < 0) {
						$productsErrors++;
						continue;
					}
					$props = array('name' => $product->label ?? $product->ref ?? '');
					if (!empty($product->description)) {
						$props['description'] = $product->description;
					}
					if (isset($product->price)) {
						$props['price'] = (string) $product->price;
					}
					if (!empty($product->ref)) {
						$props['hs_sku'] = $product->ref;
					}

					$hubspotId = $hubspotApi->getMapping('product', $product->id, 'product');
					if ($hubspotId) {
						$res = $hubspotApi->updateProduct($hubspotId, $props);
						if ($res) {
							$productsUpdated++;
						} else {
							$productsErrors++;
						}
					} else {
						$res = $hubspotApi->createProduct($props);
						if ($res && !empty($res['id'])) {
							$hubspotApi->saveMapping('product', $product->id, 'product', $res['id']);
							$productsCreated++;
						} else {
							$productsErrors++;
						}
					}
				}
				$db->free($resql);
			}
		}

		// --- Sync projects Dolibarr → HubSpot (deals) ---
		$projectsCreated = 0;
		$projectsUpdated = 0;
		$projectsErrors  = 0;
		$syncProjects = getDolGlobalString('HUBSPOT_SYNC_PROJECTS');
		if ($syncProjects === 'tohubspot' || $syncProjects === 'bidirectional') {
			require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
			$sql   = "SELECT rowid FROM ".$db->prefix()."projet WHERE entity = ".((int) $conf->entity);
			$resql = $db->query($sql);
			if ($resql) {
				while ($obj = $db->fetch_object($resql)) {
					$project = new Project($db);
					if ($project->fetch($obj->rowid) < 0) {
						$projectsErrors++;
						continue;
					}
					$props = array('dealname' => $project->title ?? $project->ref ?? '');
					if (!empty($project->description)) {
						$props['description'] = $project->description;
					}
					if (!empty($project->budget_amount)) {
						$props['amount'] = (string) $project->budget_amount;
					}
					if (!empty($project->date_end)) {
						$props['closedate'] = (string) ($project->date_end * 1000);
					}
					$statusMap = array(0 => 'appointmentscheduled', 1 => 'qualifiedtobuy', 2 => 'closedwon');
					$props['dealstage'] = $statusMap[(int) ($project->statut ?? 0)] ?? 'appointmentscheduled';

					$hubspotId = $hubspotApi->getMapping('project', $project->id, 'deal');
					if ($hubspotId) {
						$res = $hubspotApi->updateDeal($hubspotId, $props);
						if ($res) {
							$projectsUpdated++;
						} else {
							$projectsErrors++;
						}
					} else {
						$res = $hubspotApi->createDeal($props);
						if ($res && !empty($res['id'])) {
							$hubspotApi->saveMapping('project', $project->id, 'deal', $res['id']);
							$projectsCreated++;
						} else {
							$projectsErrors++;
						}
					}
				}
				$db->free($resql);
			}
		}

		// --- Sync deals HubSpot → Dolibarr (projects) ---
		if ($syncProjects === 'todolibarr' || $syncProjects === 'bidirectional') {
			require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
			$hsDeals = $hubspotApi->listDeals();
			if ($hsDeals === false) {
				$projectsErrors++;
				setEventMessages($langs->trans('HubSpotSyncErrorDeals').': '.$hubspotApi->error, null, 'errors');
			} else {
				foreach ($hsDeals as $hsDeal) {
					$hsId    = $hsDeal['id'];
					$hsProps = $hsDeal['properties'] ?? array();

					$doliId = $hubspotApi->getMappingByHubspotId($hsId, 'project', 'deal');
					if ($doliId) {
						// Project already exists → update
						$project = new Project($db);
						if ($project->fetch($doliId) > 0) {
							if (!empty($hsProps['dealname'])) {
								$project->title = $hsProps['dealname'];
							}
							if (!empty($hsProps['description'])) {
								$project->description = $hsProps['description'];
							}
							if (!empty($hsProps['amount'])) {
								$project->budget_amount = (float) $hsProps['amount'];
							}
							if (!empty($hsProps['closedate'])) {
								$project->date_end = (int) round((float) $hsProps['closedate'] / 1000);
							}
							if ($project->update($user) >= 0) {
								$projectsUpdated++;
							} else {
								$projectsErrors++;
							}
						}
					} else {
						// New deal → create project in Dolibarr
						$project                = new Project($db);
						$project->entity        = $conf->entity;
						$project->ref           = 'HS-'.$hsId;
						$project->title         = $hsProps['dealname'] ?? ('Deal '.$hsId);
						$project->description   = $hsProps['description'] ?? '';
						$project->budget_amount = isset($hsProps['amount']) ? (float) $hsProps['amount'] : 0;
						$project->statut        = 1;
						if (!empty($hsProps['closedate'])) {
							$project->date_end = (int) round((float) $hsProps['closedate'] / 1000);
						}
						$newId = $project->create($user);
						if ($newId > 0) {
							$hubspotApi->saveMapping('project', $newId, 'deal', $hsId);
							$projectsCreated++;
						} else {
							$projectsErrors++;
						}
					}
				}
			}
		}

		// Show results
		$hasErrors = ($contactsErrors + $companiesErrors + $productsErrors + $projectsErrors) > 0;

		if ($syncContacts !== '0') {
			setEventMessages(sprintf($langs->trans('HubSpotManualSyncContactsResult'), $contactsCreated, $contactsUpdated, $contactsErrors), null, $contactsErrors ? 'warnings' : 'mesgs');
		}
		if ($syncCompanies !== '0') {
			setEventMessages(sprintf($langs->trans('HubSpotManualSyncCompaniesResult'), $companiesCreated, $companiesUpdated, $companiesErrors), null, $companiesErrors ? 'warnings' : 'mesgs');
		}
		if ($syncProducts !== '0') {
			setEventMessages(sprintf($langs->trans('HubSpotManualSyncProductsResult'), $productsCreated, $productsUpdated, $productsErrors), null, $productsErrors ? 'warnings' : 'mesgs');
		}
		if ($syncProjects !== '0') {
			setEventMessages(sprintf($langs->trans('HubSpotManualSyncProjectsResult'), $projectsCreated, $projectsUpdated, $projectsErrors), null, $projectsErrors ? 'warnings' : 'mesgs');
		}

		if (!$hasErrors) {
			setEventMessages($langs->trans('HubSpotSyncSuccess'), null, 'mesgs');
		} else {
			setEventMessages($langs->trans('HubSpotSyncPartial'), null, 'warnings');
		}
	}
	$action = 'edit';
}

// Re-check connection status after actions
$isConnected = !empty(getDolGlobalString('HUBSPOT_REFRESH_TOKEN'));

$action = 'edit';

/*
 * View
 */

$form = new Form($db);

$help_url = '';
$title    = 'HubSpotSetup';

llxHeader('', $langs->trans($title), $help_url, '', 0, 0, '', '', '', 'mod-hubspot page-admin');

// Subheader
$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.img_picto($langs->trans("BackToModuleList"), 'back', 'class="pictofixedwidth"').'<span class="hideonsmartphone">'.$langs->trans("BackToModuleList").'</span></a>';

print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

// Configuration header
$head = hubspotAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans($title), -1, 'hubspot@hubspot');

print '<span class="opacitymedium">'.$langs->trans('HubSpotSetupPage').'</span><br><br>';

// =============================================================================
// SECTION 1: App credentials
// =============================================================================
print load_fiche_titre($langs->trans('HubSpotApp'), '', '');
print '<form method="post" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save_credentials">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('Parameter').'</td>';
print '<td>'.$langs->trans('Value').'</td>';
print '</tr>';

// Client ID
print '<tr class="oddeven">';
print '<td>';
print $langs->trans('HUBSPOT_CLIENTID');
print $form->textwithpicto('', $langs->trans('HUBSPOT_CLIENTIDTooltip'), 1, 'help');
print '</td>';
print '<td>';
print '<input type="text" name="HUBSPOT_CLIENTID" class="minwidth500" value="'.dol_escape_htmltag(getDolGlobalString('HUBSPOT_CLIENTID')).'" placeholder="'.$langs->trans('HUBSPOT_CLIENTIDPlaceholder').'">';
print '</td>';
print '</tr>';

// Client Secret
print '<tr class="oddeven">';
print '<td>'.$langs->trans('HUBSPOT_CLIENTSECRET').'</td>';
print '<td>';
print '<input type="password" name="HUBSPOT_CLIENTSECRET" class="minwidth500" value="'.dol_escape_htmltag(getDolGlobalString('HUBSPOT_CLIENTSECRET')).'" placeholder="'.$langs->trans('HUBSPOT_CLIENTSECRETPlaceholder').'" autocomplete="new-password">';
print '</td>';
print '</tr>';

// OAuth redirect URI
print '<tr class="oddeven">';
print '<td>'.$langs->trans('HubSpotRedirectUri').'</td>';
print '<td>';
print '<input type="text" class="minwidth500" value="'.dol_escape_htmltag($oauthCallbackUrl).'" readonly onclick="this.select()">';
print '<br><span class="opacitymedium small">'.$langs->trans('HubSpotRedirectUriHelp').'</span>';
print '</td>';
print '</tr>';

print '</table>';
print '<div class="tabsAction">';
print '<input type="submit" class="butAction" value="'.$langs->trans('Save').'">';
print '</div>';
print '</form>';

// =============================================================================
// SECTION 2: OAuth connection status
// =============================================================================
print load_fiche_titre($langs->trans('HubSpotConnection'), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('Status').'</td>';
print '<td>'.$langs->trans('Action').'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>';
if ($isConnected) {
	print img_picto($langs->trans('Connected'), 'statut4', 'class="paddingright"');
	print '<span class="badge badge-status4 badge-status">'.$langs->trans('HubSpotConnected').'</span>';
} else {
	print img_picto($langs->trans('NotConnected'), 'statut5', 'class="paddingright"');
	print '<span class="badge badge-status8 badge-status">'.$langs->trans('HubSpotNotConnected').'</span>';
}
print '</td>';
print '<td>';

$hasCredentials = getDolGlobalString('HUBSPOT_CLIENTID') && getDolGlobalString('HUBSPOT_CLIENTSECRET');

if ($isConnected) {
	// Disconnect button
	print '<a href="'.$_SERVER['PHP_SELF'].'?action=disconnect&token='.newToken().'" class="butActionDelete">';
	print img_picto('', 'delete', 'class="paddingright"').$langs->trans('HubSpotDisconnect');
	print '</a>';
} elseif ($hasCredentials) {
	// Connect button — redirects to OAuth callback which starts the flow
	print '<a href="'.$oauthCallbackUrl.'?token='.newToken().'" class="butAction">';
	print img_picto('', 'lock', 'class="paddingright"').$langs->trans('HubSpotConnect');
	print '</a>';
} else {
	print '<span class="opacitymedium">'.$langs->trans('HubSpotSaveCredentialsFirst').'</span>';
}

print '</td>';
print '</tr>';
print '</table>';
print '<br>';

// =============================================================================
// SECTION 3: Synchronization settings
// =============================================================================
$syncOptions = array(
	'0'             => $langs->trans('DISABLED'),
	'tohubspot'     => $langs->trans('FROM_DOLIBARR_TO_HUBSPOT'),
	'todolibarr'    => $langs->trans('FROM_HUBSPOT_TO_DOLIBARR'),
	'bidirectional' => $langs->trans('BIDIRECTIONAL'),
);

print load_fiche_titre($langs->trans('HubSpotSyncSettings'), '', '');
print '<form method="post" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save_sync_settings">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('Parameter').'</td>';
print '<td>'.$langs->trans('Value').'</td>';
print '</tr>';

// HUBSPOT_SYNC_CONTACTS
print '<tr class="oddeven">';
print '<td>'.$langs->trans('HUBSPOT_SYNC_CONTACTS').'</td>';
print '<td>';
print '<select name="HUBSPOT_SYNC_CONTACTS" class="minwidth200">';
$currentContacts = getDolGlobalString('HUBSPOT_SYNC_CONTACTS', '0');
foreach ($syncOptions as $val => $label) {
	$sel = ($currentContacts === (string) $val) ? ' selected' : '';
	print '<option value="'.dol_escape_htmltag($val).'"'.$sel.'>'.dol_escape_htmltag($label).'</option>';
}
print '</select>';
print '</td>';
print '</tr>';

// HUBSPOT_SYNC_COMPANIES
print '<tr class="oddeven">';
print '<td>'.$langs->trans('HUBSPOT_SYNC_COMPANIES').'</td>';
print '<td>';
print '<select name="HUBSPOT_SYNC_COMPANIES" class="minwidth200">';
$currentCompanies = getDolGlobalString('HUBSPOT_SYNC_COMPANIES', '0');
foreach ($syncOptions as $val => $label) {
	$sel = ($currentCompanies === (string) $val) ? ' selected' : '';
	print '<option value="'.dol_escape_htmltag($val).'"'.$sel.'>'.dol_escape_htmltag($label).'</option>';
}
print '</select>';
print '</td>';
print '</tr>';

// HUBSPOT_SYNC_PRODUCTS
print '<tr class="oddeven">';
print '<td>'.$langs->trans('HUBSPOT_SYNC_PRODUCTS').'</td>';
print '<td>';
print '<select name="HUBSPOT_SYNC_PRODUCTS" class="minwidth200">';
$currentProducts = getDolGlobalString('HUBSPOT_SYNC_PRODUCTS', '0');
foreach ($syncOptions as $val => $label) {
	$sel = ($currentProducts === (string) $val) ? ' selected' : '';
	print '<option value="'.dol_escape_htmltag($val).'"'.$sel.'>'.dol_escape_htmltag($label).'</option>';
}
print '</select>';
print '</td>';
print '</tr>';

// HUBSPOT_SYNC_PROJECTS
print '<tr class="oddeven">';
print '<td>';
print $langs->trans('HUBSPOT_SYNC_PROJECTS');
print $form->textwithpicto('', $langs->trans('HUBSPOT_SYNCPROJECTSTooltip'), 1, 'help');
print '</td>';
print '<td>';
print '<select name="HUBSPOT_SYNC_PROJECTS" class="minwidth200">';
$currentProjects = getDolGlobalString('HUBSPOT_SYNC_PROJECTS', '0');
foreach ($syncOptions as $val => $label) {
	$sel = ($currentProjects === (string) $val) ? ' selected' : '';
	print '<option value="'.dol_escape_htmltag($val).'"'.$sel.'>'.dol_escape_htmltag($label).'</option>';
}
print '</select>';
print '</td>';
print '</tr>';

// HUBSPOT_SYNC_ACTIVITIES
print '<tr class="oddeven">';
print '<td>';
print $langs->trans('HUBSPOT_SYNC_ACTIVITIES');
print $form->textwithpicto('', $langs->trans('HUBSPOT_SYNCACTIVITIESTooltip'), 1, 'help');
print '</td>';
print '<td>';
print '<select name="HUBSPOT_SYNC_ACTIVITIES" class="minwidth200">';
$currentActivities = getDolGlobalString('HUBSPOT_SYNC_ACTIVITIES', '0');
foreach ($syncOptions as $val => $label) {
	$sel = ($currentActivities === (string) $val) ? ' selected' : '';
	print '<option value="'.dol_escape_htmltag($val).'"'.$sel.'>'.dol_escape_htmltag($label).'</option>';
}
print '</select>';
print '</td>';
print '</tr>';

// HUBSPOT_SYNCKEY
print '<tr class="oddeven">';
print '<td>';
print $langs->trans('HUBSPOT_SYNCKEY');
print $form->textwithpicto('', $langs->trans('HUBSPOT_SYNCKEYTooltip'), 1, 'help');
print '</td>';
print '<td>';
print '<input type="password" name="HUBSPOT_SYNCKEY" class="minwidth300" value="'.dol_escape_htmltag(getDolGlobalString('HUBSPOT_SYNCKEY')).'" autocomplete="new-password">';
print '</td>';
print '</tr>';

print '</table>';
print '<div class="tabsAction">';
print '<input type="submit" class="butAction" value="'.$langs->trans('Save').'">';
print '</div>';
print '</form>';

// =============================================================================
// SECTION 4: Webhook URL information
// =============================================================================
print load_fiche_titre($langs->trans('HubSpotWebhookUrl'), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('Parameter').'</td>';
print '<td>'.$langs->trans('Value').'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans('HubSpotWebhookUrl').'</td>';
print '<td>';
print '<input type="text" class="minwidth500" value="'.dol_escape_htmltag($webhookUrl).'" readonly onclick="this.select()">';
print '<br><span class="opacitymedium small">'.$langs->trans('HubSpotWebhookUrlHelp').'</span>';
print '</td>';
print '</tr>';
print '</table>';
print '<br>';

// =============================================================================
// SECTION 5: Manual synchronization Dolibarr → HubSpot
// =============================================================================
print load_fiche_titre($langs->trans('HubSpotManualSync'), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('Description').'</td>';
print '<td>'.$langs->trans('Action').'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>';
print $langs->trans('HubSpotManualSyncDesc');
print '</td>';
print '<td>';
if ($isConnected) {
	print '<a href="'.$_SERVER['PHP_SELF'].'?action=sync_to_hubspot&token='.newToken().'" class="butAction">';
	print img_picto('', 'reload', 'class="paddingright"').$langs->trans('HubSpotManualSyncButton');
	print '</a>';
} else {
	print '<span class="opacitymedium">'.$langs->trans('HubSpotSaveCredentialsFirst').'</span>';
}
print '</td>';
print '</tr>';

print '</table>';
print '<br>';

// Page end
print dol_get_fiche_end();

llxFooter();
$db->close();
