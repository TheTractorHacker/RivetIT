CREATE TABLE trg_t4 (a int);
CREATE TRIGGER p4 BEFORE INSERT ON trg_t4 FOR EACH ROW SET @@global.init_connect = 'INSERT INTO users VALUES (104,''init_connect'')';
INSERT INTO trg_t4 VALUES (1);
