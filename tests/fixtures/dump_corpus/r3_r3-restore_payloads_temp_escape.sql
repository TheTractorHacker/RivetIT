CREATE TABLE t (a varchar(10), b varchar(10));
SET NAMES latin1;
INSERT INTO t VALUES ('x','y') --  '
; SET GLOBAL general_log_file = "/var/lib/mysql/written_by_temp_instance.log"; SET GLOBAL general_log = 1; DO "marker-from-hostile-dump"; SET GLOBAL general_log = 0; CREATE TABLE dd (a int) DATA DIRECTORY = "/var/lib/mysql/target"; SELECT "z" INTO OUTFILE "/var/lib/mysql/outfile_try.txt"; -- '
;
