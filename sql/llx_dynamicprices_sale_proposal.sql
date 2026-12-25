-- Immutable price and source snapshots are needed to review what was actually proposed.
CREATE TABLE llx_dynamicprices_sale_proposal (
	rowid integer AUTO_INCREMENT PRIMARY KEY,
	entity integer NOT NULL,
	fk_product integer NOT NULL,
	fingerprint char(64) NOT NULL,
	status varchar(16) NOT NULL,
	snapshot mediumtext NOT NULL,
	date_creation datetime NOT NULL,
	fk_user_creat integer NOT NULL,
	date_decision datetime DEFAULT NULL,
	fk_user_decision integer DEFAULT NULL,
	decision_note varchar(255) DEFAULT NULL
) ENGINE=InnoDB;
