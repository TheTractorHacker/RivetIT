-- Demo data for the Asset Trash page, the asset Network card and the interface mask / gateway / DNS fields (32-assets.md).
-- Depends on 00-core.sql / 10-infrastructure.sql (departments, SRV-FILE-01). Looked up by name; re-runnable and additive only.
-- Trashed assets also carry asset_archived_at (that is what "Move to Trash" writes); the Assets list never shows them.

SET NAMES utf8mb4;
SET @fin = (SELECT client_id FROM clients WHERE client_name = 'Finance & Accounting' LIMIT 1);
SET @exe = (SELECT client_id FROM clients WHERE client_name = 'Executive Office' LIMIT 1);
SET @hq  = (SELECT location_id FROM locations WHERE location_name = 'Headquarters - Madison' LIMIT 1);

INSERT INTO assets (asset_type, asset_name, asset_tag, asset_description, asset_make, asset_model, asset_serial, asset_status, asset_location_id, asset_client_id, asset_created_at, asset_archived_at, asset_trashed_at, asset_lc_wait, asset_lc_wait_at)
SELECT 'Laptop', 'LT-FIN-OLD-05', 'SRM-0051', 'Replaced in the laptop refresh', 'Dell', 'Latitude 5490', '7XK2M23', 'Retired', @hq, @fin, NOW() - INTERVAL 40 DAY, NOW() - INTERVAL 5 DAY, NOW() - INTERVAL 5 DAY, NULL, NULL
WHERE NOT EXISTS (SELECT 1 FROM assets WHERE asset_name = 'LT-FIN-OLD-05');
INSERT INTO assets (asset_type, asset_name, asset_tag, asset_description, asset_make, asset_model, asset_serial, asset_status, asset_location_id, asset_client_id, asset_created_at, asset_archived_at, asset_trashed_at, asset_lc_wait, asset_lc_wait_at)
SELECT 'Printer', 'PRN-EXEC-OLD-02', 'SRM-0052', 'Duplicate record entered by mistake', 'HP', 'LaserJet M404', 'PHBK123456', 'Retired', @hq, @exe, NOW() - INTERVAL 60 DAY, NOW() - INTERVAL 22 DAY, NOW() - INTERVAL 22 DAY, NULL, NULL
WHERE NOT EXISTS (SELECT 1 FROM assets WHERE asset_name = 'PRN-EXEC-OLD-02');
INSERT INTO assets (asset_type, asset_name, asset_tag, asset_description, asset_make, asset_model, asset_serial, asset_status, asset_location_id, asset_client_id, asset_created_at, asset_archived_at, asset_trashed_at, asset_lc_wait, asset_lc_wait_at)
SELECT 'Desktop', 'DT-EXEC-OLD-04', 'SRM-0053', 'Old reception PC', 'Lenovo', 'ThinkCentre M720', 'MJ0A9BC1', 'Retired', @hq, @exe, NOW() - INTERVAL 90 DAY, NOW() - INTERVAL 31 DAY, NOW() - INTERVAL 31 DAY, 'Core refused: remote management is turned off', NOW() - INTERVAL 1 DAY
WHERE NOT EXISTS (SELECT 1 FROM assets WHERE asset_name = 'DT-EXEC-OLD-04');

INSERT INTO asset_history (asset_history_status, asset_history_description, asset_history_asset_id)
SELECT 'Trashed', CONCAT('Alex Morgan moved ', a.asset_name, ' to the Trash'), a.asset_id FROM assets a
WHERE a.asset_name IN ('LT-FIN-OLD-05', 'PRN-EXEC-OLD-02', 'DT-EXEC-OLD-04')
  AND NOT EXISTS (SELECT 1 FROM asset_history h WHERE h.asset_history_asset_id = a.asset_id AND h.asset_history_status = 'Trashed');

-- Network card (public IP reported by the RMM; 203.0.113.10 is the Headquarters WAN IP seeded for the Locations page, so the card says it matches) and the Layer-3 fields on the file server's interfaces.
UPDATE assets SET asset_public_ip = '203.0.113.10' WHERE asset_name = 'SRV-FILE-01' AND (asset_public_ip IS NULL OR asset_public_ip = '');
UPDATE asset_interfaces i JOIN assets a ON a.asset_id = i.interface_asset_id
   SET i.interface_subnet = '255.255.255.0', i.interface_gateway = '10.10.1.1', i.interface_dns = '10.10.1.5, 1.1.1.1'
 WHERE a.asset_name = 'SRV-FILE-01' AND i.interface_name = 'NIC1' AND i.interface_subnet IS NULL;
