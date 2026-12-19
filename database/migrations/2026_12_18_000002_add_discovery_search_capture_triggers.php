<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $addressTable = $this->configuredTable('addressing.database.tables.addresses', 'addresses');
        $addressablesTable = $this->configuredTable('addressing.database.tables.addressables', 'addressables');
        $quotedAddressablesTable = $this->quoteIdentifier($addressablesTable);

        if (Schema::hasTable('discovery_search_outbox')) {
            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX IF NOT EXISTS discovery_search_outbox_pending_document_unique
                ON discovery_search_outbox (surface, record_id)
                WHERE status = 'pending'
                SQL);
        }

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_enqueue(p_surface text, p_record_id text, p_operation text)
            RETURNS void
            LANGUAGE plpgsql
            AS $fn$
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN;
                END IF;

                IF p_surface IS NULL OR btrim(p_surface) = '' OR p_record_id IS NULL OR btrim(p_record_id) = '' THEN
                    RETURN;
                END IF;

                INSERT INTO discovery_search_outbox (
                    id, surface, record_id, operation, document_revision, status, attempts,
                    available_at, lease_token, lease_expires_at, last_error, completed_at, created_at, updated_at
                ) VALUES (
                    uuidv7(), p_surface, p_record_id, COALESCE(NULLIF(p_operation, ''), 'upsert'), NULL, 'pending', 0,
                    NULL, NULL, NULL, NULL, NULL, clock_timestamp(), clock_timestamp()
                )
                ON CONFLICT DO NOTHING;
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_root()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            DECLARE
                v_surface text;
                v_old_id uuid;
                v_new_id uuid;
                v_ids uuid[];
                v_related uuid;
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                v_surface := CASE TG_TABLE_NAME
                    WHEN 'events' THEN 'events'
                    WHEN 'institutions' THEN 'institutions'
                    WHEN 'persons' THEN 'persons'
                    WHEN 'references' THEN 'references'
                    WHEN 'venues' THEN 'venues'
                    ELSE NULL
                END;

                IF v_surface IS NULL THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP = 'INSERT' THEN
                    v_new_id := NEW.id;
                ELSIF TG_OP = 'DELETE' THEN
                    v_old_id := OLD.id;
                ELSE
                    v_old_id := OLD.id;
                    v_new_id := NEW.id;
                END IF;

                v_ids := ARRAY[v_old_id, v_new_id];

                IF TG_OP = 'DELETE' THEN
                    PERFORM discovery_search_capture_enqueue(v_surface, v_old_id::text, 'delete');
                ELSE
                    PERFORM discovery_search_capture_enqueue(v_surface, v_new_id::text, 'upsert');
                END IF;

                IF TG_OP = 'UPDATE' AND v_old_id IS DISTINCT FROM v_new_id THEN
                    PERFORM discovery_search_capture_enqueue(v_surface, v_old_id::text, 'delete');
                END IF;

                IF TG_TABLE_NAME = 'institutions' THEN
                    FOR v_related IN
                        SELECT DISTINCT iv.venue_id FROM institution_venue iv WHERE iv.institution_id = ANY (v_ids)
                    LOOP
                        PERFORM discovery_search_capture_enqueue('venues', v_related::text, 'upsert');
                    END LOOP;

                    FOR v_related IN
                        SELECT DISTINCT e.id FROM events e WHERE e.institution_id = ANY (v_ids)
                    LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;
                ELSIF TG_TABLE_NAME = 'persons' THEN
                    FOR v_related IN
                        SELECT DISTINCT ei.event_id FROM event_involvements ei
                        WHERE ei.involveable_id = ANY (v_ids)
                          AND ei.involveable_type IN ('person', 'App\Features\Persons\Models\Person')
                    LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;

                    FOR v_related IN
                        SELECT DISTINCT rc.reference_id FROM reference_contributors rc
                        WHERE rc.contributor_id = ANY (v_ids)
                          AND rc.contributor_type IN ('person', 'App\Features\Persons\Models\Person')
                    LOOP
                        PERFORM discovery_search_capture_enqueue('references', v_related::text, 'upsert');
                    END LOOP;
                ELSIF TG_TABLE_NAME = 'venues' THEN
                    FOR v_related IN
                        SELECT DISTINCT e.id FROM events e WHERE e.default_venue_id = ANY (v_ids)
                    LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;
                ELSIF TG_TABLE_NAME = 'references' THEN
                    FOR v_related IN
                        SELECT DISTINCT er.event_id FROM event_references er
                        WHERE er.referenceable_id = ANY (v_ids)
                          AND er.referenceable_type IN ('reference', 'App\Features\References\Models\Reference')
                    LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;

                    FOR v_related IN
                        SELECT DISTINCT r.id FROM "references" r WHERE r.parent_id = ANY (v_ids)
                    LOOP
                        PERFORM discovery_search_capture_enqueue('references', v_related::text, 'upsert');
                    END LOOP;
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_event_child()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP = 'DELETE' THEN
                    PERFORM discovery_search_capture_enqueue('events', OLD.event_id::text, 'upsert');
                ELSE
                    PERFORM discovery_search_capture_enqueue('events', NEW.event_id::text, 'upsert');
                END IF;

                IF TG_OP = 'UPDATE' AND OLD.event_id IS DISTINCT FROM NEW.event_id THEN
                    PERFORM discovery_search_capture_enqueue('events', OLD.event_id::text, 'upsert');
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_institution_name()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    PERFORM discovery_search_capture_enqueue('institutions', NEW.institution_id::text, 'upsert');
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    PERFORM discovery_search_capture_enqueue('institutions', OLD.institution_id::text, 'upsert');
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_person_name()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    PERFORM discovery_search_capture_enqueue('persons', NEW.person_id::text, 'upsert');
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    PERFORM discovery_search_capture_enqueue('persons', OLD.person_id::text, 'upsert');
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_reference_child()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    PERFORM discovery_search_capture_enqueue('references', NEW.reference_id::text, 'upsert');
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    PERFORM discovery_search_capture_enqueue('references', OLD.reference_id::text, 'upsert');
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_institution_venue()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            DECLARE
                v_related uuid;
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    PERFORM discovery_search_capture_enqueue('institutions', NEW.institution_id::text, 'upsert');
                    PERFORM discovery_search_capture_enqueue('venues', NEW.venue_id::text, 'upsert');

                    FOR v_related IN SELECT id FROM events WHERE institution_id = NEW.institution_id OR default_venue_id = NEW.venue_id LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    PERFORM discovery_search_capture_enqueue('institutions', OLD.institution_id::text, 'upsert');
                    PERFORM discovery_search_capture_enqueue('venues', OLD.venue_id::text, 'upsert');

                    FOR v_related IN SELECT id FROM events WHERE institution_id = OLD.institution_id OR default_venue_id = OLD.venue_id LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_venue_child()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            DECLARE
                v_related uuid;
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    PERFORM discovery_search_capture_enqueue('venues', NEW.venue_id::text, 'upsert');

                    FOR v_related IN SELECT id FROM events WHERE default_venue_id = NEW.venue_id LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    PERFORM discovery_search_capture_enqueue('venues', OLD.venue_id::text, 'upsert');

                    FOR v_related IN SELECT id FROM events WHERE default_venue_id = OLD.venue_id LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_title_assignment()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') AND NEW.titleable_type IN ('person', 'App\Features\Persons\Models\Person') THEN
                    PERFORM discovery_search_capture_enqueue('persons', NEW.titleable_id::text, 'upsert');
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') AND OLD.titleable_type IN ('person', 'App\Features\Persons\Models\Person') THEN
                    PERFORM discovery_search_capture_enqueue('persons', OLD.titleable_id::text, 'upsert');
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_mapped(p_type text, p_id uuid)
            RETURNS void
            LANGUAGE plpgsql
            AS $fn$
            DECLARE
                v_surface text;
                v_related uuid;
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN;
                END IF;

                v_surface := CASE
                    WHEN p_type IN ('event', 'App\Features\Events\Models\Event') THEN 'events'
                    WHEN p_type IN ('institution', 'App\Features\Institutions\Models\Institution') THEN 'institutions'
                    WHEN p_type IN ('person', 'App\Features\Persons\Models\Person') THEN 'persons'
                    WHEN p_type IN ('reference', 'App\Features\References\Models\Reference') THEN 'references'
                    WHEN p_type IN ('venue', 'App\Features\Places\Models\Venue') THEN 'venues'
                    ELSE NULL
                END;

                IF v_surface IS NULL THEN
                    RETURN;
                END IF;

                PERFORM discovery_search_capture_enqueue(v_surface, p_id::text, 'upsert');

                IF v_surface = 'institutions' THEN
                    FOR v_related IN SELECT id FROM events WHERE institution_id = p_id LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;
                ELSIF v_surface = 'venues' THEN
                    FOR v_related IN SELECT id FROM events WHERE default_venue_id = p_id LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;
                ELSIF v_surface = 'persons' THEN
                    FOR v_related IN
                        SELECT DISTINCT event_id FROM event_involvements
                        WHERE involveable_id = p_id
                          AND involveable_type IN ('person', 'App\Features\Persons\Models\Person')
                    LOOP
                        PERFORM discovery_search_capture_enqueue('events', v_related::text, 'upsert');
                    END LOOP;
                END IF;
            END;
            $fn$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_addressable()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    PERFORM discovery_search_capture_mapped(NEW.addressable_type, NEW.addressable_id);
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    PERFORM discovery_search_capture_mapped(OLD.addressable_type, OLD.addressable_id);
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        DB::statement(sprintf(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_address()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            DECLARE
                v_addressable record;
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) IS DISTINCT FROM 'on' THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    FOR v_addressable IN
                        SELECT a.addressable_type, a.addressable_id
                        FROM %s a
                        WHERE a.address_id = NEW.id
                    LOOP
                        PERFORM discovery_search_capture_mapped(v_addressable.addressable_type, v_addressable.addressable_id);
                    END LOOP;
                END IF;

                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    FOR v_addressable IN
                        SELECT a.addressable_type, a.addressable_id
                        FROM %s a
                        WHERE a.address_id = OLD.id
                    LOOP
                        PERFORM discovery_search_capture_mapped(v_addressable.addressable_type, v_addressable.addressable_id);
                    END LOOP;
                END IF;

                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL, $quotedAddressablesTable, $quotedAddressablesTable));

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION discovery_search_capture_facility_type()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            BEGIN
                IF current_setting('ilmu360.discovery_capture', true) = 'on' AND TG_OP <> 'INSERT' THEN
                    PERFORM discovery_search_capture_enqueue('venues', venue_id::text, 'upsert')
                    FROM venue_facilities WHERE facility_type_id = OLD.id;
                END IF;
                RETURN COALESCE(NEW, OLD);
            END;
            $fn$
            SQL);

        $triggerMap = [
            'facility_types' => 'discovery_search_capture_facility_type',
            'events' => 'discovery_search_capture_root',
            'institutions' => 'discovery_search_capture_root',
            'persons' => 'discovery_search_capture_root',
            'references' => 'discovery_search_capture_root',
            'venues' => 'discovery_search_capture_root',
            'event_occurrences' => 'discovery_search_capture_event_child',
            'event_sessions' => 'discovery_search_capture_event_child',
            'event_locations' => 'discovery_search_capture_event_child',
            'event_classifications' => 'discovery_search_capture_event_child',
            'event_involvements' => 'discovery_search_capture_event_child',
            'event_time_expressions' => 'discovery_search_capture_event_child',
            'event_references' => 'discovery_search_capture_event_child',
            'event_links' => 'discovery_search_capture_event_child',
            'event_languages' => 'discovery_search_capture_event_child',
            'event_audiences' => 'discovery_search_capture_event_child',
            'institution_names' => 'discovery_search_capture_institution_name',
            'institution_venue' => 'discovery_search_capture_institution_venue',
            'person_names' => 'discovery_search_capture_person_name',
            'title_assignments' => 'discovery_search_capture_title_assignment',
            'venue_facilities' => 'discovery_search_capture_venue_child',
            'reference_contributors' => 'discovery_search_capture_reference_child',
            $addressablesTable => 'discovery_search_capture_addressable',
            $addressTable => 'discovery_search_capture_address',
        ];

        foreach ($triggerMap as $table => $function) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $quotedTable = $this->quoteIdentifier($table);
            $quotedFunction = $this->quoteIdentifier($function);

            DB::statement("DROP TRIGGER IF EXISTS discovery_search_capture_trg ON {$quotedTable}");
            DB::statement("CREATE TRIGGER discovery_search_capture_trg AFTER INSERT OR UPDATE OR DELETE ON {$quotedTable} FOR EACH ROW EXECUTE FUNCTION {$quotedFunction}()");
        }
    }

    private function configuredTable(string $key, string $fallback): string
    {
        $value = config($key);

        return is_string($value) && preg_match('/^[a-z][a-z0-9_]*$/', $value) === 1 ? $value : $fallback;
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
};
