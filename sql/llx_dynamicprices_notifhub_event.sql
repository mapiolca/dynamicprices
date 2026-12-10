-- Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr>
-- SPDX-License-Identifier: GPL-3.0-or-later

CREATE TABLE llx_dynamicprices_notifhub_event (
	entity integer DEFAULT 1 NOT NULL,
	fk_event bigint NOT NULL,
	PRIMARY KEY (entity, fk_event)
) ENGINE=InnoDB;
