SELECT set_config('extraction.owner_role', :'owner_role', false);

DO $$
DECLARE
    index_name text;
    definition text;
    predicate text;
    indexed_column text;
    expected_column text;
    foreign_key_name text;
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

    FOREACH foreign_key_name IN ARRAY ARRAY[
        'event_locations_venue_space_id_foreign',
        'ticket_ticket_type_seating_options_seat_section_id_foreign'
    ] LOOP
        SELECT pg_get_constraintdef(oid)
          INTO definition
          FROM pg_constraint
         WHERE conname = foreign_key_name AND contype = 'f' AND convalidated
           AND confdeltype = 'r' AND pg_table_is_visible(conrelid);
        IF definition IS NULL THEN
            RAISE EXCEPTION 'Missing validated restrictive foreign key: %', foreign_key_name;
        END IF;
        RAISE NOTICE '%', definition;
    END LOOP;
END $$;
