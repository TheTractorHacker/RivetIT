-- Demo data for the 26.10.84-91 changes in the Infrastructure part of the user guide:
--   * Location WAN IP addresses (DB 2.6.243) and a public IP reported by devices (DB 2.6.244), so the Locations list shows
--     a matching address, a backup line, a "Seen" chip with a Use button, and the asset page Network card has data.
--   * Shared central vendors (DB 2.6.240).
--   * Network interface subnet mask, default gateway and DNS servers (DB 2.6.250).
-- Idempotent: only fills empty values / re-sets the same values. Needs 00-core.sql and 10-infrastructure.sql, and a database at 2.6.250 or later.

UPDATE locations SET location_wan_ip = '203.0.113.10, 198.51.100.20'
 WHERE location_name = 'Headquarters - Madison' AND (location_wan_ip IS NULL OR location_wan_ip = '');
UPDATE locations SET location_wan_ip = '203.0.113.40'
 WHERE location_name = 'Plant 1 - Sun Prairie' AND (location_wan_ip IS NULL OR location_wan_ip = '');

-- What the devices report: HQ firewall matches the first WAN IP; a spare laptop reports another address (amber "Seen" chip);
-- the plant workstation matches; the Milwaukee tablet reports an address nobody has entered yet (blue "Seen" chip).
UPDATE assets SET asset_public_ip = '203.0.113.10' WHERE asset_name = 'FW-EDGE-01'  AND (asset_public_ip IS NULL OR asset_public_ip = '');
UPDATE assets SET asset_public_ip = '203.0.113.10' WHERE asset_name = 'LT-EXEC-01'  AND (asset_public_ip IS NULL OR asset_public_ip = '');
UPDATE assets SET asset_public_ip = '192.0.2.200'  WHERE asset_name = 'LT-SPARE-01' AND (asset_public_ip IS NULL OR asset_public_ip = '');
UPDATE assets SET asset_public_ip = '203.0.113.40' WHERE asset_name = 'WS-ENG-02'   AND (asset_public_ip IS NULL OR asset_public_ip = '');
UPDATE assets SET asset_public_ip = '192.0.2.77'   WHERE asset_name = 'TAB-RCV-01'  AND (asset_public_ip IS NULL OR asset_public_ip = '');

-- Central vendors available to every department.
UPDATE vendors SET vendor_shared = 1 WHERE vendor_client_id = 0 AND vendor_name IN ('NameHarbor Domains', 'Cobalt Cloud Hosting', 'Meridian Business Internet');

-- Interface layer-3 details.
UPDATE asset_interfaces i JOIN assets a ON a.asset_id = i.interface_asset_id
   SET i.interface_subnet = '255.255.255.0', i.interface_gateway = '10.10.1.1', i.interface_dns = '10.10.1.10, 1.1.1.1'
 WHERE a.asset_name = 'SRV-FILE-01' AND i.interface_name = 'NIC1' AND (i.interface_subnet IS NULL OR i.interface_subnet = '');
UPDATE asset_interfaces i JOIN assets a ON a.asset_id = i.interface_asset_id
   SET i.interface_subnet = '/24', i.interface_gateway = '10.10.1.1', i.interface_dns = '10.10.1.10'
 WHERE a.asset_name = 'SW-CORE-01' AND i.interface_name = 'mgmt' AND (i.interface_subnet IS NULL OR i.interface_subnet = '');
