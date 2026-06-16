# HUBSPOT FOR [DOLIBARR ERP & CRM](https://www.dolibarr.org)

## Features

Description of the module...

<!--
![Screenshot hubspot](img/screenshot_hubspot.png?raw=true "HubSpot"){imgmd}
-->

Other external modules are available on [Dolistore.com](https://www.dolistore.com).

## Translations

Translations can be completed manually by editing files in the module directories under `langs`.

<!--
This module contains also a sample configuration for Transifex, under the hidden directory [.tx](.tx), so it is possible to manage translation using this service.

For more information, see the [translator's documentation](https://wiki.dolibarr.org/index.php/Translator_documentation).

There is a [Transifex project](https://transifex.com/projects/p/dolibarr-module-template) for this module.
-->


## Installation

Prerequisites: You must have Dolibarr ERP & CRM software installed. You can download it from [Dolistore.org](https://www.dolibarr.org).
You can also get a ready-to-use instance in the cloud from https://saas.dolibarr.org


### From the ZIP file and GUI interface

If the module is a ready-to-deploy zip file, so with a name `module_xxx-version.zip` (e.g., when downloading it from a marketplace like [Dolistore](https://www.dolistore.com)),
go to menu `Home> Setup> Modules> Deploy external module` and upload the zip file.

<!--

Note: If this screen tells you that there is no "custom" directory, check that your setup is correct:

- In your Dolibarr installation directory, edit the `htdocs/conf/conf.php` file and check that following lines are not commented:

    ```php
    //$dolibarr_main_url_root_alt ...
    //$dolibarr_main_document_root_alt ...
    ```

- Uncomment them if necessary (delete the leading `//`) and assign the proper value according to your Dolibarr installation

    For example :

    - UNIX:
        ```php
        $dolibarr_main_url_root_alt = '/custom';
        $dolibarr_main_document_root_alt = '/var/www/Dolibarr/htdocs/custom';
        ```

    - Windows:
        ```php
        $dolibarr_main_url_root_alt = '/custom';
        $dolibarr_main_document_root_alt = 'C:/My Web Sites/Dolibarr/htdocs/custom';
        ```
-->

<!--

### From a GIT repository

Clone the repository in `$dolibarr_main_document_root_alt/hubspot`

```shell
cd ....../custom
git clone git@github.com:gitlogin/hubspot.git hubspot
```

-->

### HubSpot Application Setup

Before configuring the module in Dolibarr, you must set up a HubSpot application in your [HubSpot developer account](https://developers.hubspot.com/).

#### OAuth Scopes

When creating or configuring your HubSpot OAuth application, you must authorize the following scopes:

| Scope | Purpose |
|-------|---------|
| `crm.objects.contacts.read` | Read contacts from HubSpot |
| `crm.objects.contacts.write` | Create and update contacts in HubSpot |
| `crm.objects.companies.read` | Read companies from HubSpot |
| `crm.objects.companies.write` | Create and update companies in HubSpot |
| `crm.objects.products.read` | Read products from HubSpot |
| `crm.objects.products.write` | Create and update products in HubSpot |
| `crm.objects.deals.read` | Read deals from HubSpot |
| `crm.objects.deals.write` | Create and update deals in HubSpot |

#### Webhook Subscriptions

In the **Webhooks** section of your HubSpot application, you must create subscriptions for the following event types. The webhook target URL must be set to:

```
https://your-dolibarr-instance.example.com/custom/hubspot/hubspot_webhook_handler.php
```

The following subscriptions must be enabled:

**Contacts**
- `contact.creation`
- `contact.propertyChange`
- `contact.deletion`

**Companies**
- `company.creation`
- `company.propertyChange`
- `company.deletion`

**Products**
- `product.creation`
- `product.propertyChange`
- `product.deletion`

**Deals** (synchronized as Projects in Dolibarr)
- `deal.creation`
- `deal.propertyChange`
- `deal.deletion`

**Meetings** (synchronized as agenda events in Dolibarr)
- `meeting.creation`
- `meeting.propertyChange`
- `meeting.deletion`

**Calls** (synchronized as phone call events in Dolibarr)
- `call.creation`
- `call.propertyChange`
- `call.deletion`

**Emails** (synchronized as email events in Dolibarr)
- `email.creation`
- `email.propertyChange`
- `email.deletion`

> **Note:** The webhook signature is validated using the `X-HubSpot-Signature` header (HMAC-SHA256 of `clientSecret + requestBody`). Make sure to copy your HubSpot application's **Client Secret** into the module configuration in Dolibarr.

### Final steps

Using your browser:

  - Log into Dolibarr as a super-administrator
  - Go to "Setup"> "Modules"
  - You should now be able to find and enable the module
  - Go to the module configuration page and fill in your HubSpot **Client ID** and **Client Secret**
  - Click the **Connect with HubSpot** button to authorize the OAuth connection



## Licenses

### Main code

GPLv3 or (at your option) any later version. See file COPYING for more information.

### Documentation

All texts and readme's are licensed under [GFDL](https://www.gnu.org/licenses/fdl-1.3.en.html).
