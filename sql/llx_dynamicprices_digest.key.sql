ALTER TABLE llx_dynamicprices_digest ADD UNIQUE INDEX uk_dp_digest_day (entity, report_day);
ALTER TABLE llx_dynamicprices_digest ADD INDEX idx_dp_digest_status (entity, status, rowid);
