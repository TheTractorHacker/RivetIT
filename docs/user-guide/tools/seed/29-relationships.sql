-- Demo data for Relationships (entity links) on asset, domain, certificate and service pages.
-- Depends on 10-infrastructure.sql (assets, domains, certificates, services) and 20-knowledge.php (KB articles).
-- Looked up by name; re-runnable (rows are matched on the unique key before insert).
-- Rule of the app: both ends belong to the same department unless one of them is company-wide (a KB article or vendor).

SET NAMES utf8mb4;
SET @u_alex = (SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example' LIMIT 1);

DROP TEMPORARY TABLE IF EXISTS tmp_links;
CREATE TEMPORARY TABLE tmp_links (
  src_type VARCHAR(30), src_name VARCHAR(255), dst_type VARCHAR(30), dst_name VARCHAR(255), link_type VARCHAR(20), note VARCHAR(500)
);
INSERT INTO tmp_links VALUES
 ('asset','VM-ERP-01','asset','SRV-APP-01','runs_on','ERP virtual machine is hosted on the application server'),
 ('asset','FW-EDGE-01','kb_article','Firewall Change Procedure','documented_by',NULL),
 ('asset','PRN-HQ-01','kb_article','Connecting to the Office Printer','documented_by',NULL),
 ('asset','LT-EXEC-01','kb_article','Laptop Imaging and Deployment Runbook','documented_by',NULL),
 ('service','Corporate Email & Calendar','domain','summitridge.example','depends_on','Mail routing records live on this domain'),
 ('service','Internet & Firewall','asset','FW-EDGE-01','depends_on',NULL),
 ('service','Internet & Firewall','asset','SW-CORE-01','depends_on',NULL),
 ('certificate','Employee portal','domain','summitridge.example','related',NULL),
 ('domain','summitridge.example','vendor','NameHarbor Domains','supported_by','Registrar of record');

-- resolve names to ids per type
INSERT INTO entity_links (client_id, src_type, src_id, dst_type, dst_id, link_type, note, created_by)
SELECT COALESCE(NULLIF(s.cid,0), d.cid, 0), t.src_type, s.id, t.dst_type, d.id, t.link_type, t.note, @u_alex
FROM tmp_links t
JOIN (
  SELECT 'asset' ty, asset_id id, asset_name nm, asset_client_id cid FROM assets
  UNION ALL SELECT 'service', service_id, service_name, service_client_id FROM services
  UNION ALL SELECT 'domain', domain_id, domain_name, domain_client_id FROM domains
  UNION ALL SELECT 'certificate', certificate_id, certificate_name, certificate_client_id FROM certificates
) s ON s.ty = t.src_type AND s.nm = t.src_name
JOIN (
  SELECT 'asset' ty, asset_id id, asset_name nm, asset_client_id cid FROM assets
  UNION ALL SELECT 'domain', domain_id, domain_name, domain_client_id FROM domains
  UNION ALL SELECT 'kb_article', kb_article_id, kb_article_title, kb_article_client_id FROM kb_articles
  UNION ALL SELECT 'vendor', vendor_id, vendor_name, vendor_client_id FROM vendors
) d ON d.ty = t.dst_type AND d.nm = t.dst_name
WHERE NOT EXISTS (SELECT 1 FROM entity_links e WHERE e.src_type = t.src_type AND e.src_id = s.id AND e.dst_type = t.dst_type AND e.dst_id = d.id AND e.link_type = t.link_type);

DROP TEMPORARY TABLE tmp_links;
