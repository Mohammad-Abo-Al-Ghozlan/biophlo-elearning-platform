-- Run once as the administrator of a NEW, dedicated PostgreSQL 17 project.
-- Passwords are assigned separately with psql's \password; this file contains none.
\set ON_ERROR_STOP on

BEGIN;

CREATE ROLE biophlo_migrator LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE
    NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 4;
CREATE ROLE biophlo_runtime LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE
    NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 12;

-- Managed project admins may not be superusers. Give the bootstrap admin an
-- explicit SET ROLE path for schema ownership, not automatic inheritance.
GRANT biophlo_migrator TO CURRENT_USER WITH INHERIT FALSE, SET TRUE;
CREATE SCHEMA biophlo AUTHORIZATION biophlo_migrator;

-- PostgreSQL 15+ defaults normally deny this already; assert the boundary for
-- this dedicated project. Do not run this file on a shared legacy database.
REVOKE CREATE ON SCHEMA public FROM PUBLIC, biophlo_runtime;
SELECT format('REVOKE CREATE ON DATABASE %I FROM PUBLIC, biophlo_runtime', current_database()) \gexec

SET LOCAL ROLE biophlo_migrator;
REVOKE ALL ON SCHEMA biophlo FROM PUBLIC;
GRANT USAGE ON SCHEMA biophlo TO biophlo_runtime;
ALTER DEFAULT PRIVILEGES REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
RESET ROLE;

ALTER ROLE biophlo_runtime SET statement_timeout = '5s';
ALTER ROLE biophlo_runtime SET idle_in_transaction_session_timeout = '10s';

COMMIT;
