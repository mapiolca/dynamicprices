-- The rendered daily report is frozen for all delivery attempts.
CREATE TABLE llx_dynamicprices_digest (
	rowid integer AUTO_INCREMENT PRIMARY KEY,
	entity integer NOT NULL,
	report_day date NOT NULL,
	date_start datetime NOT NULL,
	date_end datetime NOT NULL,
	status varchar(16) NOT NULL,
	subject varchar(255) NOT NULL,
	body mediumtext NOT NULL
) ENGINE=InnoDB;
