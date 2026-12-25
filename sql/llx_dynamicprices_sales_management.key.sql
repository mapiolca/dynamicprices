ALTER TABLE llx_dynamicprices_sales_management ADD UNIQUE INDEX uk_dp_sales_entity_product (entity, fk_product);
ALTER TABLE llx_dynamicprices_sales_management ADD INDEX idx_dp_sales_product (fk_product);
