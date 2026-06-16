-- Copyright (C) 2026 SuperAdmin <bonnet@dites.team>
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.

--
-- Table to store mapping between Dolibarr objects and HubSpot IDs
--

CREATE TABLE IF NOT EXISTS llx_hubspot_mapping (
	rowid         INT AUTO_INCREMENT NOT NULL,
	dolibarr_type VARCHAR(50) NOT NULL,    -- 'contact', 'thirdparty', 'product'
	dolibarr_id   INT NOT NULL,            -- rowid of the Dolibarr object
	hubspot_type  VARCHAR(50) NOT NULL,    -- 'contact', 'company', 'product'
	hubspot_id    VARCHAR(50) NOT NULL,    -- HubSpot object ID
	entity        INT DEFAULT 1 NOT NULL,
	date_creation DATETIME NOT NULL,
	tms           TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (rowid),
	UNIQUE KEY uk_hubspot_mapping (dolibarr_type, dolibarr_id, hubspot_type, entity),
	KEY idx_hubspot_mapping_id (hubspot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
