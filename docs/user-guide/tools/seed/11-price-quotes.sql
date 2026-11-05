-- Demo data for the Price Quotes page: one quote in every status plus an archived one.
-- Fictional prices in the company currency. Depends on 00-core.sql (departments, users).
-- Re-runnable: it removes only the quotes it created (matched by title) and inserts them again.

SET NAMES utf8mb4;

SET @u_alex   = (SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example' LIMIT 1);
SET @u_priya  = (SELECT user_id FROM users WHERE user_email = 'priya.nair@summitridge.example' LIMIT 1);

DELETE i FROM price_quote_items i JOIN price_quotes q ON q.price_quote_id = i.price_quote_item_price_quote_id
 WHERE q.price_quote_title IN ('Engineering workstation refresh','Plant floor tablet rollout','Finance laptop replacements',
   'Warehouse Wi-Fi access points','Conference room display upgrade','HR document scanner');
DELETE FROM price_quotes WHERE price_quote_title IN ('Engineering workstation refresh','Plant floor tablet rollout','Finance laptop replacements',
   'Warehouse Wi-Fi access points','Conference room display upgrade','HR document scanner');

INSERT INTO price_quotes (price_quote_title, price_quote_description, price_quote_status, price_quote_client_id,
                          price_quote_created_by, price_quote_updated_by, price_quote_created_at, price_quote_updated_at, price_quote_archived_at)
SELECT x.title, x.descr, x.st, c.client_id, @u_priya, @u_priya,
       DATE_SUB(NOW(), INTERVAL x.age DAY), DATE_SUB(NOW(), INTERVAL x.upd DAY),
       IF(x.arch = 1, DATE_SUB(NOW(), INTERVAL 3 DAY), NULL)
FROM (
  SELECT 'Engineering workstation refresh' AS title, 'Replace the four oldest CAD workstations. Prices from the Lakeshore reseller quote, valid 30 days.' AS descr,
         'Sent' AS st, 'Engineering' AS dept, 9 AS age, 6 AS upd, 0 AS arch
  UNION ALL SELECT 'Plant floor tablet rollout', 'Ruggedised tablets with cases for the quality inspection stations.', 'Accepted', 'Production', 21, 12, 0
  UNION ALL SELECT 'Finance laptop replacements', 'Two laptops for month-end staff, with docking stations.', 'Draft', 'Finance & Accounting', 2, 2, 0
  UNION ALL SELECT 'Warehouse Wi-Fi access points', 'Extra access points for the dock and the mezzanine.', 'Declined', 'Warehouse & Logistics', 30, 24, 0
  UNION ALL SELECT 'Conference room display upgrade', 'One 75-inch display with a wall mount for the main conference room.', 'Sent', 'Executive Office', 5, 4, 0
  UNION ALL SELECT 'HR document scanner', 'Duplex sheet-fed scanner for the HR office. Superseded by a leased unit.', 'Declined', 'Human Resources', 60, 50, 1
) x JOIN clients c ON c.client_name = x.dept;

INSERT INTO price_quote_items (price_quote_item_price_quote_id, price_quote_item_description, price_quote_item_quantity, price_quote_item_unit_price, price_quote_item_order)
SELECT q.price_quote_id, i.descr, i.qty, i.price, i.ord
FROM (
  SELECT 'Engineering workstation refresh' AS t, 'Workstation, 32 GB RAM, 1 TB SSD, discrete graphics' AS descr, 4 AS qty, 2150.00 AS price, 1 AS ord
  UNION ALL SELECT 'Engineering workstation refresh', '27-inch monitor', 8, 289.00, 2
  UNION ALL SELECT 'Engineering workstation refresh', 'Three-year on-site warranty upgrade', 4, 165.00, 3
  UNION ALL SELECT 'Engineering workstation refresh', 'Imaging and delivery', 1, 240.00, 4
  UNION ALL SELECT 'Plant floor tablet rollout', 'Rugged 10-inch tablet', 6, 649.00, 1
  UNION ALL SELECT 'Plant floor tablet rollout', 'Protective case with hand strap', 6, 59.50, 2
  UNION ALL SELECT 'Plant floor tablet rollout', 'Wall charging dock (6 bays)', 1, 189.00, 3
  UNION ALL SELECT 'Finance laptop replacements', 'Business laptop, 16 GB RAM, 512 GB SSD', 2, 1385.00, 1
  UNION ALL SELECT 'Finance laptop replacements', 'USB-C docking station', 2, 219.00, 2
  UNION ALL SELECT 'Warehouse Wi-Fi access points', 'Wi-Fi 6 access point, ceiling mount', 3, 179.00, 1
  UNION ALL SELECT 'Warehouse Wi-Fi access points', 'Cabling and installation (per drop)', 3, 120.00, 2
  UNION ALL SELECT 'Conference room display upgrade', '75-inch commercial display', 1, 1890.00, 1
  UNION ALL SELECT 'Conference room display upgrade', 'Wall mount and installation', 1, 260.00, 2
  UNION ALL SELECT 'HR document scanner', 'Duplex sheet-fed document scanner', 1, 745.00, 1
) i JOIN price_quotes q ON q.price_quote_title = i.t;
