-- Run ONCE on the database before enabling client registration.
--
-- Core `users` has:
--   CONSTRAINT chk_role CHECK (role IN ('super_admin','admin','moderator','user','guest'))
-- That rejects the `developer` role (and every other plugin-defined role), so registering a client
-- fails with a constraint error. Drop it; roles are defined by plugins, not by this fixed list.
--
-- MySQL 8.0.19+ and MariaDB 10.2.1+:
ALTER TABLE `users` DROP CONSTRAINT `chk_role`;

-- MySQL 8.0.16 to 8.0.18 only (no generic DROP CONSTRAINT yet):
-- ALTER TABLE `users` DROP CHECK `chk_role`;
