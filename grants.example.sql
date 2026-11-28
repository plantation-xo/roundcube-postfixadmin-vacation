-- Adjust the schema, account host and password for your installation.
CREATE USER 'roundcube_vacation'@'localhost' IDENTIFIED BY 'REPLACE_WITH_A_GENERATED_PASSWORD';
GRANT SELECT (username, active)
    ON postfixadmin.mailbox TO 'roundcube_vacation'@'localhost';
GRANT SELECT (address, goto, active), UPDATE (goto, modified)
    ON postfixadmin.alias TO 'roundcube_vacation'@'localhost';
GRANT SELECT (email, active, activefrom, activeuntil, subject, body),
      INSERT (email, subject, body, cache, domain, created, active, activefrom, activeuntil, interval_time),
      UPDATE (active, subject, body, activefrom, activeuntil, modified)
    ON postfixadmin.vacation TO 'roundcube_vacation'@'localhost';
GRANT SELECT (on_vacation), DELETE
    ON postfixadmin.vacation_notification TO 'roundcube_vacation'@'localhost';
