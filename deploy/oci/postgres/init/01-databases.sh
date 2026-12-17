#!/usr/bin/env bash
# First start of the Postgres volume only: the Receita CNPJ copy and WuzAPI get their own role and database.
set -euo pipefail
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
     -v receita_db="$RECEITA_DB_DATABASE" -v receita_user="$RECEITA_DB_USERNAME" -v receita_pw="$RECEITA_DB_PASSWORD" \
     -v wuzapi_pw="$WUZAPI_DB_PASSWORD" <<'SQL'
CREATE ROLE :"receita_user" LOGIN PASSWORD :'receita_pw';
CREATE DATABASE :"receita_db" OWNER :"receita_user";
CREATE ROLE wuzapi LOGIN PASSWORD :'wuzapi_pw';
CREATE DATABASE wuzapi OWNER wuzapi;
SQL
