# Roundcube Vacation for PostfixAdmin

Adds **Settings → Vacation** to Roundcube. Mailbox users can enable or disable their automatic reply and set dates, a subject, and a plain-text message. The plugin uses the signed-in Roundcube username. It updates the vacation rule and delivery alias in one transaction and preserves other destinations and the existing reply interval. A new rule defaults to one reply per sender.

## Requirements

- The deployment this draft is based on used Roundcube 1.6.6, PHP 8.3 with PDO MySQL and mbstring, PostfixAdmin 3.3.13, and MySQL 8.0. Other combinations need testing.
- Roundcube usernames must be full mailbox addresses. The PostfixAdmin schema must use the standard table and column names without table prefixes. The mailbox delivery alias must already exist. The vacation, alias, and vacation notification tables must use a transactional engine such as InnoDB.
- The PostfixAdmin virtual vacation transport and autoresponder must already work. The responder determines whether to send a reply and must honor the stored date range and interval. Date fields use the database's timezone. The end date includes that day for newly selected dates.

## Install

1. Copy `mail_vacation.php` and the `localization/` directory into `plugins/mail_vacation/` in Roundcube's plugin directory. Use the plugin directory documented by your Roundcube package.
2. Review and apply `grants.example.sql` with a generated password. The database account needs read access to mailbox status, limited writes to vacation and alias fields, and permission to clear notification history when a vacation is re-enabled.
3. Copy `mail-vacation-db.example.php` to `/etc/roundcube/mail-vacation-db.php` outside the web root. Set the DSN, database credentials, and the same autoresponder domain configured in PostfixAdmin and Postfix. Restrict the file to the administrator and PHP service account, for example mode `0640` owned by `root:www-data`.
4. Append `mail_vacation` to Roundcube's configured plugin list and open **Settings → Vacation**.
5. Test with a mailbox that has forwarding. Enable and disable the reply and verify that normal delivery and forwarding both continue. Send an eligible inbound message to verify the autoresponder separately.

To disable the plugin, remove it from the Roundcube plugin list. Existing vacation rules can still be managed through PostfixAdmin.

## Languages

The menu and form labels cover the 88 locale IDs shipped by the Roundcube 1.6.6 installation used for testing. English is the fallback for other locale IDs. Detailed plugin validation messages are in English. The translations have not all been reviewed by native speakers.
