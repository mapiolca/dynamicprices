ALTER TABLE llx_dynamicprices_digest_delivery ADD UNIQUE INDEX uk_dp_digest_dest (entity, fk_digest, address_hash);
ALTER TABLE llx_dynamicprices_digest_delivery ADD INDEX idx_dp_digest_user (entity, fk_user);
