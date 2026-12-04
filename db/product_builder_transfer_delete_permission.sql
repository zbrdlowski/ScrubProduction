-- Transfer D-base deletion is a separate, opt-in permission.
-- No roles or employee overrides are granted; superadmin (legacy level 900) is allowed by the application.
SET NAMES utf8mb4;
INSERT INTO auth_permissions (permission_key,module_key,label,description,risk_level,sort_order,is_active)
VALUES ('products.transfers.delete','Products','Vymazávať záznamy Transfer D-base','Trvalé vymazanie iba nespracovaných transferov. Dokončené transfery a väzby na produkty zostávajú chránené.','critical',620,1)
ON DUPLICATE KEY UPDATE module_key=VALUES(module_key),label=VALUES(label),description=VALUES(description),risk_level=VALUES(risk_level),sort_order=VALUES(sort_order);
