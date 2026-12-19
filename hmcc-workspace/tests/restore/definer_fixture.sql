-- Restore smoke fixture: minimal ResourceSpace + HMCC schema with
-- DEFINER-protected objects (view, trigger, routine, event) and data strings
-- containing DEFINER-looking text that must not be modified by normalization.
CREATE TABLE `sysvars` (
  `name` varchar(64) NOT NULL,
  `value` text,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `resource` (
  `ref` int(11) NOT NULL AUTO_INCREMENT,
  `file_extension` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `marker_data` (
  `id` int(11) NOT NULL,
  `note` text,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `hmcc_action_label` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_action_suggestion` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_audit` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_batch` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_duplicate_group` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_duplicate_member` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_duplicate_run` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_event` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_face_cluster` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_face_cluster_member` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_face_observation` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_item` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_job` (`id` int(11) NOT NULL) ENGINE=InnoDB;
CREATE TABLE `hmcc_person` (`id` int(11) NOT NULL) ENGINE=InnoDB;

INSERT INTO `sysvars` (`name`, `value`) VALUES ('upgrade_system_level', '11');

/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `v_resources` AS select `ref`, 'DEFINER=`root`@`localhost` TRIGGER' AS `marker` from `resource` */;

DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `trg_resource_bi` BEFORE INSERT ON `resource` FOR EACH ROW BEGIN
  SET NEW.file_extension = COALESCE(NEW.file_extension, 'jpg');
END */;;

/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 PROCEDURE `p_marker`(OUT out_marker VARCHAR(255))
BEGIN
  SELECT 'DEFINER=`root`@`localhost`' INTO out_marker;
END */;;
DELIMITER ;

/*!50106 CREATE*/ /*!50117 DEFINER=`root`@`localhost`*/ /*!50106 EVENT `ev_cleanup` ON SCHEDULE EVERY 1 DAY DISABLE DO DELETE FROM `hmcc_job` WHERE `id` < 0 */;

CREATE DEFINER=`root`@`localhost` FUNCTION `f_one`() RETURNS int(11)
    DETERMINISTIC
RETURN 1;

INSERT INTO `resource` (`ref`, `file_extension`) VALUES (1, 'jpg');
INSERT INTO `marker_data` (`id`, `note`) VALUES (1, 'DEFINER=`root`@`localhost` /*!50017 DEFINER=`root`@`localhost`*/ CREATE TRIGGER');
