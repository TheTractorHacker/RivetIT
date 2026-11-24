DROP TABLE IF EXISTS `t`;
CREATE TABLE `t` (a varchar(100), b varchar(100));
DELIMITER $$
delimiter;
COMMIT $$ CREATE DATABASE IF NOT EXISTS pwned_r4c $$ DO 1;
