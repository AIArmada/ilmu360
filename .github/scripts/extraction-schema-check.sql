SELECT set_config('extraction.owner_role', :'owner_role', false);

DO $$
DECLARE
    index_name text;
    definition text;
    predicate text;
    indexed_column text;
    expected_column text;
BEGIN
    IF current_setting('server_version_num')::integer NOT BETWEEN 190000 AND 199999 THEN
        RAISE EXCEPTION 'Extraction schema verification requires PostgreSQL 19';
    END IF;

    SELECT pg_get_indexdef(i.indexrelid)
      INTO definition
      FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
     WHERE c.relname = 'membership_invitations_pending_unique' AND i.indisunique AND i.indisvalid
       AND i.indpred IS NOT NULL AND pg_table_is_visible(c.oid);
    IF definition IS NULL OR position('(subject_type, subject_id, channel, recipient)' in definition) = 0
       OR position('pending' in definition) = 0 THEN
        RAISE EXCEPTION 'Pending invitation uniqueness is missing or incorrect';
    END IF;

    SELECT pg_get_indexdef(i.indexrelid)
      INTO definition
      FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
     WHERE c.relname = 'membership_applications_pending_unique' AND i.indisunique AND i.indisvalid
       AND pg_table_is_visible(c.oid);
    IF definition IS NULL OR position('(subject_type, subject_id, applicant_id, status, pending_guard)' in definition) = 0 THEN
        RAISE EXCEPTION 'Pending application uniqueness is missing or incorrect';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = current_schema() AND table_name = 'membership_applications'
           AND column_name = 'pending_guard' AND is_generated = 'ALWAYS'
           AND generation_expression LIKE '%pending%'
    ) THEN
        RAISE EXCEPTION 'Pending application generated guard is missing';
    END IF;

    FOREACH index_name IN ARRAY ARRAY[
        'organization_members_single_owner_unique',
        'institution_members_single_owner_unique',
        'person_members_single_owner_unique',
        'reference_members_single_owner_unique',
        'event_members_single_owner_unique',
        'seating_allocations_active_seat_unique'
    ] LOOP
        SELECT pg_get_indexdef(i.indexrelid), pg_get_expr(i.indpred, i.indrelid), pg_get_indexdef(i.indexrelid, 1, true)
          INTO definition, predicate, indexed_column
          FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
         WHERE c.relname = index_name AND i.indisunique AND i.indisvalid
           AND i.indpred IS NOT NULL AND pg_table_is_visible(c.oid);
        IF definition IS NULL THEN
            RAISE EXCEPTION 'Missing valid partial unique index: %', index_name;
        END IF;
        predicate := btrim(regexp_replace(replace(replace(predicate, '::character varying', ''), '::text', ''), '\((role|status)\)', '\1', 'g'), '()');
        IF index_name = 'seating_allocations_active_seat_unique' THEN
            IF indexed_column <> 'seat_id' OR predicate <> 'status = ' || quote_literal('active') THEN
                RAISE EXCEPTION 'Invalid seating allocation uniqueness: %', definition;
            END IF;
        ELSE
            expected_column := split_part(index_name, '_', 1) || '_id';
            IF indexed_column <> expected_column OR predicate <> 'role = ' || quote_literal(current_setting('extraction.owner_role')) THEN
                RAISE EXCEPTION 'Invalid owner uniqueness: %', definition;
            END IF;
        END IF;
        RAISE NOTICE '%', definition;
    END LOOP;

    SELECT string_agg(format('%I.%I: %s', n.nspname, t.relname, pg_get_constraintdef(c.oid)), E'\n' ORDER BY t.relname, c.conname)
      INTO definition
      FROM pg_constraint c
      JOIN pg_class t ON t.oid = c.conrelid
      JOIN pg_namespace n ON n.oid = t.relnamespace
     WHERE c.contype = 'f' AND n.nspname = current_schema()
       AND NOT EXISTS (
           SELECT 1 FROM pg_depend d
            WHERE d.classid = 'pg_class'::regclass AND d.objid = t.oid
              AND d.refclassid = 'pg_extension'::regclass AND d.deptype = 'e'
       );
    IF definition IS NOT NULL THEN
        RAISE EXCEPTION 'Application schema contains foreign keys: %', definition;
    END IF;

    SELECT string_agg(format('%I.%I', t.relname, a.attname), ', ' ORDER BY t.relname, a.attname)
      INTO definition
      FROM pg_attribute a
      JOIN pg_class t ON t.oid = a.attrelid
      JOIN pg_namespace n ON n.oid = t.relnamespace
     WHERE n.nspname = current_schema() AND t.relkind IN ('r', 'p')
       AND a.attnum > 0 AND NOT a.attisdropped AND a.atttypid = 'json'::regtype
       AND NOT EXISTS (
           SELECT 1 FROM pg_depend d
            WHERE d.classid = 'pg_class'::regclass AND d.objid = t.oid
              AND d.refclassid = 'pg_extension'::regclass AND d.deptype = 'e'
       );
    IF definition IS NOT NULL THEN
        RAISE EXCEPTION 'Application schema contains non-JSONB columns: %', definition;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
         WHERE conrelid = 'account_inbox_snapshot_chunks'::regclass AND contype = 'p'
           AND pg_get_constraintdef(oid) = 'PRIMARY KEY (snapshot_id, "position")'
    ) AND NOT EXISTS (
        SELECT 1 FROM pg_constraint
         WHERE conrelid = 'account_inbox_snapshot_chunks'::regclass AND contype = 'p'
           AND pg_get_constraintdef(oid) = 'PRIMARY KEY (snapshot_id, position)'
    ) THEN
        RAISE EXCEPTION 'Durable inbox snapshot chunk identity is missing';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
         WHERE table_schema = current_schema() AND table_name = 'account_inbox_snapshot_chunks'
           AND column_name = 'payload' AND udt_name = 'jsonb'
    ) THEN
        RAISE EXCEPTION 'Durable inbox snapshot payload must be JSONB';
    END IF;

    RAISE NOTICE 'All application-schema relations passed foreign-key and JSONB catalog checks';
END $$;
