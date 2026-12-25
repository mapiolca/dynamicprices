-- Immutable snapshots preserve the comparison even after the supplier tariff changes or disappears.
CREATE TABLE llx_dynamicprices_supplier_price_log (
	rowid bigint AUTO_INCREMENT PRIMARY KEY,
	entity integer DEFAULT 1 NOT NULL,
	fk_supplier_price integer NOT NULL,
	fk_product integer NOT NULL,
	fk_soc integer NOT NULL,
	revision bigint NOT NULL,
	event_type varchar(16) NOT NULL,
	origin varchar(16) NOT NULL,
	fk_user_author integer,
	date_event datetime NOT NULL,
	date_creation datetime NOT NULL,
	old_snapshot text,
	new_snapshot text,
	native_cursor bigint DEFAULT 0 NOT NULL
) ENGINE=innodb;
