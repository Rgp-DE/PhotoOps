-- PhotoOps — sidik jari READ-ONLY untuk memverifikasi backup sebelum/sesudah restore (schema public di lokal, photoops di Supabase).
--   psql -h localhost -U postgres -d <database> -v ON_ERROR_STOP=1 -v skema=public -f database/demo/sidik_data.sql > sidik.txt
-- Keluaran harus IDENTIK antara database sumber dan database hasil restore: jumlah baris + md5 isi setiap tabel (kecuali
-- sesi_php), nilai sequence, jumlah objek per jenis, jumlah constraint per jenis, pemilik dan ACL setiap objek.
-- Tidak mengubah apa pun (BEGIN READ ONLY ... ROLLBACK). Tidak mencetak isi baris, hanya md5-nya.

\set ON_ERROR_STOP on
\set QUIET on
\if :{?skema}
\else
    DO $$ BEGIN RAISE EXCEPTION 'BERHENTI: -v skema=<public|photoops> wajib diisi.'; END $$;
\endif
\pset tuples_only on
\pset format unaligned

BEGIN READ ONLY;
SET LOCAL TimeZone = 'UTC';
SET LOCAL DateStyle = 'ISO, YMD';
SET LOCAL IntervalStyle = 'postgres';
SET LOCAL extra_float_digits = 3;
SELECT set_config('photoops.sidik_skema', :'skema', true) AS _skema \gset

SELECT format('DATA|tabel %s: %s baris, md5 %s', c.relname, (xpath('/row/n/text()', q.x))[1], (xpath('/row/h/text()', q.x))[1])
FROM pg_class c
JOIN pg_namespace s ON s.oid = c.relnamespace
CROSS JOIN LATERAL query_to_xml(
    format('SELECT COUNT(*) AS n, COALESCE(md5(string_agg(t::text, %L ORDER BY t::text)), %L) AS h FROM %I.%I t', '|', '-', s.nspname, c.relname),
    false, true, '') AS q(x)
WHERE s.nspname = current_setting('photoops.sidik_skema') AND c.relkind = 'r' AND c.relname <> 'sesi_php'
ORDER BY c.relname;

SELECT format('DATA|sequence %s: last_value %s, is_called %s', c.relname, (xpath('/row/v/text()', q.x))[1], (xpath('/row/c/text()', q.x))[1])
FROM pg_class c
JOIN pg_namespace s ON s.oid = c.relnamespace
CROSS JOIN LATERAL query_to_xml(format('SELECT last_value AS v, is_called AS c FROM %I.%I', s.nspname, c.relname), false, true, '') AS q(x)
WHERE s.nspname = current_setting('photoops.sidik_skema') AND c.relkind = 'S'
ORDER BY c.relname;

SELECT format('STRUKTUR|objek jenis %s: %s', c.relkind, COUNT(*))
FROM pg_class c JOIN pg_namespace s ON s.oid = c.relnamespace
WHERE s.nspname = current_setting('photoops.sidik_skema') GROUP BY c.relkind ORDER BY c.relkind;

SELECT format('STRUKTUR|constraint jenis %s: %s', k.contype, COUNT(*))
FROM pg_constraint k JOIN pg_namespace s ON s.oid = k.connamespace
WHERE s.nspname = current_setting('photoops.sidik_skema') GROUP BY k.contype ORDER BY k.contype;

SELECT format('HAK|%s (%s) owner %s acl %s', c.relname, c.relkind, pg_get_userbyid(c.relowner), COALESCE(c.relacl::text, '-'))
FROM pg_class c JOIN pg_namespace s ON s.oid = c.relnamespace
WHERE s.nspname = current_setting('photoops.sidik_skema') AND c.relkind IN ('r', 'v', 'S')
ORDER BY c.relname;

ROLLBACK;
