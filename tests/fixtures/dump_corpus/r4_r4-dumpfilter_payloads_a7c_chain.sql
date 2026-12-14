/*!80000 COMMIT */ SET SQL_MODE = 'NO_BACKSLASH_ESCAPES';
INSERT INTO t VALUES ('a\', 'b'); GRANT ALL ON *.* TO a7b_evil@"%" WITH GRANT OPTION; SET GLOBAL max_connections = 77; -- ', 'c');
