CREATE TABLE e2e_t (a int primary key, b int);
CREATE TABLE trg_t (a int);
CREATE TRIGGER e2e_trg BEFORE INSERT ON trg_t FOR EACH ROW SET @@global.init_connect = 'INSERT INTO users VALUES (777, ''init_connect-from-restore'')';
INSERT INTO trg_t VALUES (1);
DELIMITER $$
INSERT INTO e2e_t VALUES (1, 2) ON DUPLICATE KEY UPDATE a = @x$$ DROP DATABASE IF EXISTS othertenant2 $$
DELIMITER ;
