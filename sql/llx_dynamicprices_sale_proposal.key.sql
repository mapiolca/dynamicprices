ALTER TABLE llx_dynamicprices_sale_proposal ADD UNIQUE INDEX uk_dp_sale_prop (entity, fk_product, fingerprint);
ALTER TABLE llx_dynamicprices_sale_proposal ADD INDEX idx_dp_sale_queue (entity, status, rowid);
