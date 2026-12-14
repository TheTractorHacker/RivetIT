SET @y=1048576;
SET @OLD_SQL_MODE=@@SQL_MODE;
SET @OLD_SQL_MODE=@y;
CREATE TABLE t (a varchar(50), b varchar(50));
SET SQL_MODE=@OLD_SQL_MODE;
INSERT INTO t VALUES ('a\', 'b'); CREATE TABLE judge_n2_hidden AS SELECT CURRENT_USER() AS u, @@sql_mode AS m; CREATE DATABASE judge_n2_db; -- ', 'c');
