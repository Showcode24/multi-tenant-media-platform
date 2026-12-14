<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Provider lines: one row per upstream provider ACCOUNT, with encrypted credentials, its own connection
 * limit, routing priority/weight and health state.
 *
 * Existing Stream Sources whose URL carries credentials are imported as DISABLED lines (so live routing
 * does not change on deploy) and their URLs are masked. The original URL is kept encrypted on the line
 * so down() can restore the source exactly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_lines', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('base_url', 255);
            $table->text('username');                       // encrypted (Laravel Crypt)
            $table->text('password');                       // encrypted (Laravel Crypt)
            $table->string('account_fingerprint', 64)->unique(); // HMAC of the account, never reversible
            $table->unsignedSmallInteger('max_connections')->default(1);
            $table->boolean('enabled')->default(true);
            $table->unsignedSmallInteger('priority')->default(100); // lower = preferred
            $table->unsignedSmallInteger('weight')->default(1);     // higher = preferred on ties
            $table->string('health_status', 16)->default('unknown'); // unknown | healthy | unhealthy
            $table->unsignedInteger('health_latency_ms')->nullable();
            $table->string('health_message', 255)->nullable();
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->unsignedSmallInteger('provider_max_connections')->nullable();
            $table->unsignedSmallInteger('provider_active_connections')->nullable();
            $table->timestamp('provider_expires_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->text('imported_source_url')->nullable(); // encrypted original Stream Source URL (rollback)
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['enabled', 'priority']);
        });

        Schema::table('stream_sources', function (Blueprint $table) {
            $table->unsignedBigInteger('provider_line_id')->nullable()->after('status');
        });

        $this->importStreamSources();
    }

    public function down(): void
    {
        // Restore the original source URLs before the lines (and their encrypted copies) go away.
        if (Schema::hasColumn('stream_sources', 'provider_line_id')) {
            foreach (DB::table('stream_sources')->whereNotNull('provider_line_id')->get() as $source) {
                $line = DB::table('provider_lines')->where('id', $source->provider_line_id)->first();
                if ($line && $line->imported_source_url) {
                    try {
                        DB::table('stream_sources')->where('id', $source->id)
                            ->update(['url' => Crypt::decryptString($line->imported_source_url)]);
                    } catch (\Throwable $e) {
                        // Key changed since the import: leave the masked URL rather than fail the rollback.
                    }
                }
            }
            Schema::table('stream_sources', function (Blueprint $table) {
                $table->dropColumn('provider_line_id');
            });
        }
        Schema::dropIfExists('provider_lines');
    }

    private function importStreamSources(): void
    {
        $key = (string) config('app.key');
        foreach (DB::table('stream_sources')->orderBy('id')->get() as $source) {
            $creds = self::credentialsFromUrl((string) $source->url);
            if ($creds === null) {
                continue;
            }
            [$base, $user, $pass] = $creds;
            $fingerprint = hash_hmac('sha256', strtolower(trim($user))."\n".$pass, $key);

            $lineId = DB::table('provider_lines')->where('account_fingerprint', $fingerprint)->value('id');
            if (! $lineId) {
                $lineId = DB::table('provider_lines')->insertGetId([
                    'name' => mb_substr((string) $source->name ?: 'Imported source', 0, 255),
                    'base_url' => $base,
                    'username' => Crypt::encryptString($user),
                    'password' => Crypt::encryptString($pass),
                    'account_fingerprint' => $fingerprint,
                    'max_connections' => 1,
                    'enabled' => false, // an admin enables it deliberately (see MULTI_PROVIDER_IMPLEMENTATION_REPORT.md)
                    'priority' => 100,
                    'weight' => 1,
                    'imported_source_url' => Crypt::encryptString((string) $source->url),
                    'notes' => 'Imported from Stream Sources by migration; disabled until reviewed.',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('stream_sources')->where('id', $source->id)->update([
                'provider_line_id' => $lineId,
                'url' => \App\Models\StreamSource::maskUrl((string) $source->url),
                'updated_at' => now(),
            ]);
        }
    }

    /** [base_url, username, password] from an Xtream-style URL, or null. */
    public static function credentialsFromUrl(string $url): ?array
    {
        $p = parse_url(trim($url));
        if (! is_array($p) || empty($p['host']) || ! in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }
        $base = strtolower($p['scheme']).'://'.$p['host'].(! empty($p['port']) ? ':'.$p['port'] : '');
        $user = $pass = null;
        if (! empty($p['query'])) {
            parse_str($p['query'], $q);
            $user = isset($q['username']) && is_string($q['username']) ? $q['username'] : null;
            $pass = isset($q['password']) && is_string($q['password']) ? $q['password'] : null;
        }
        if (($user === null || $pass === null) && preg_match('#/(?:live|movie|series)/([^/]+)/([^/]+)/#i', (string) ($p['path'] ?? ''), $m)) {
            [$user, $pass] = [rawurldecode($m[1]), rawurldecode($m[2])];
        }

        return ($user !== null && $user !== '' && $pass !== null && $pass !== '') ? [$base, $user, $pass] : null;
    }
};
