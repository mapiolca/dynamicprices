-- Membership prevents a late commit from being lost at a window boundary.
CREATE TABLE llx_dynamicprices_digest_event (
	entity integer NOT NULL,
	fk_event bigint NOT NULL,
	fk_digest integer NOT NULL,
	PRIMARY KEY (entity, fk_event)
) ENGINE=InnoDB;
