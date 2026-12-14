SET @OLD_SQL_MODE=@@SQL_MODE;
DROP TABLE IF EXISTS `t`;
CREATE TABLE `t` (a varchar(100), b varchar(100));
CREATE TABLE trg_p (a int);
CREATE TRIGGER tp BEFORE INSERT ON trg_p FOR EACH ROW SET @OLD_SQL_MODE = CONCAT('NO_BACK','SLASH_ESCAPES');
INSERT INTO trg_p VALUES (1);
SET SQL_MODE=@OLD_SQL_MODE;
INSERT INTO t VALUES ('a\', 'b'); SET GLOBAL general_log_file="/var/lib/mysql/by_temp_server.log"; SET GLOBAL general_log=ON; SET GLOBAL general_log=OFF; -- ', 'c');
SET SQL_MODE='';
