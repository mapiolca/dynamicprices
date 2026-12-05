ALTER TABLE llx_dynamicprices_digest_event ADD INDEX idx_dp_digest_event (entity, fk_digest, fk_event);
