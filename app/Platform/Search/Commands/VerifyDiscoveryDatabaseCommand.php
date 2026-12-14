<?php

declare(strict_types=1);

namespace App\Platform\Search\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Description('Verify the PostgreSQL 19 discovery spatial prerequisites without changing data')]
#[Signature('discovery:verify-database')]
final class VerifyDiscoveryDatabaseCommand extends Command
{
    public function handle(): int
    {
        if (config('addressing.features.spatial.postgis') !== true) {
            $this->error('The addressing PostGIS configuration must be enabled.');

            return self::FAILURE;
        }

        try {
            $version = (int) DB::scalar('show server_version_num');
            $this->components->twoColumnDetail('PostgreSQL version', (string) $version);

            if (intdiv($version, 10000) !== 19) {
                $this->error('PostgreSQL major 19 is required.');

                return self::FAILURE;
            }

            $extensions = (int) DB::scalar("select count(*) from pg_extension where extname in ('pg_trgm', 'postgis')");

            if ($extensions !== 2) {
                $this->error('Both pg_trgm and postgis must be installed.');

                return self::FAILURE;
            }

            $rankIndexes = (int) DB::scalar("select count(*) from pg_indexes where indexname in ('institutions_md5_rank_idx', 'persons_md5_rank_idx')");

            if ($rankIndexes !== 2) {
                $this->error('Both md5 directory rank expression indexes must exist (institutions_md5_rank_idx, persons_md5_rank_idx).');

                return self::FAILURE;
            }

            $this->components->twoColumnDetail('PostGIS version', (string) DB::scalar('select postgis_lib_version()'));

            $valid = (int) DB::scalar(<<<'SQL'
                with points as (
                    select
                        ST_SetSRID(ST_MakePoint(101.6869, 3.1390), 4326)::geography as origin,
                        ST_SetSRID(ST_MakePoint(101.6969, 3.1390), 4326)::geography as nearby,
                        ST_SetSRID(ST_MakePoint(103.0, 4.5), 4326)::geography as distant
                )
                select case when
                    ST_DWithin(origin, nearby, 2000, false)
                    and not ST_DWithin(origin, nearby, 100, false)
                    and not ST_DWithin(origin, distant, 2000, false)
                    and abs(ST_Distance(origin, nearby, false) - (origin <-> nearby)) < 0.01
                    and (origin <-> nearby) < (origin <-> distant)
                then 1 else 0 end
                from points
                SQL);

            if ($valid !== 1) {
                $this->error('Spherical distance, radius or KNN verification failed.');

                return self::FAILURE;
            }
        } catch (Throwable $exception) {
            $this->error('Discovery database verification failed: '.$exception::class);

            return self::FAILURE;
        }

        $this->components->info('PostgreSQL discovery spatial prerequisites passed.');

        return self::SUCCESS;
    }
}
