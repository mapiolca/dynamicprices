ALTER TABLE llx_dynamicprices_supplier_price_log ADD UNIQUE INDEX uk_dp_spl_rev (entity, fk_supplier_price, revision);
ALTER TABLE llx_dynamicprices_supplier_price_log ADD INDEX idx_dp_spl_date (entity, date_event, rowid);
ALTER TABLE llx_dynamicprices_supplier_price_log ADD INDEX idx_dp_spl_product (entity, fk_product);
ALTER TABLE llx_dynamicprices_supplier_price_log ADD INDEX idx_dp_spl_soc (entity, fk_soc);
ALTER TABLE llx_dynamicprices_supplier_price_log ADD INDEX idx_dp_spl_author (entity, fk_user_author);
ALTER TABLE llx_dynamicprices_supplier_price_log ADD INDEX idx_dp_spl_creation (entity, date_creation, rowid);
ALTER TABLE llx_dynamicprices_supplier_price_log ADD INDEX idx_dp_spl_entity_rowid (entity, rowid);
