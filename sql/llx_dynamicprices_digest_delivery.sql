CREATE TABLE llx_dynamicprices_digest_delivery (
	rowid integer AUTO_INCREMENT PRIMARY KEY,
	entity integer NOT NULL,
	fk_digest integer NOT NULL,
	fk_user integer NOT NULL,
	address_hash char(64) NOT NULL,
	status varchar(16) NOT NULL,
	attempts integer DEFAULT 0 NOT NULL,
	date_attempt datetime,
	date_sent datetime
) ENGINE=InnoDB;
