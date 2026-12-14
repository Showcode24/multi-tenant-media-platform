<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\BillingInvoice;
use App\Models\ConsoleIntegration;
use App\Models\ConsoleSetting;
use App\Models\ContentCategory;
use App\Models\ContentItem;
use App\Models\CreditTransaction;
use App\Models\EpgSchedule;
use App\Models\Package;
use App\Models\Reseller;
use App\Models\ProviderLine;
use App\Models\Server;
use App\Models\StreamSource;
use App\Models\Subscriber;
use App\Models\SupportRequest;
use App\Models\UserGroup;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /** Activity entity types that describe provider infrastructure (never shown to resellers). */
    private const INFRASTRUCTURE_ENTITIES = ['server', 'source', 'provider_line'];

    public function health()
    {
        return response()->json([
            'status' => 'operational',
            'checkedAt' => now(),
        ]);
    }

    public function bootstrap(Request $request)
    {
        $settings = ConsoleSetting::first() ?? [
            'id' => 1, 'consoleName' => 'XTREME CABLE', 'timezone' => 'Asia/Karachi',
            'operationalAlerts' => true, 'sessionTimeoutMinutes' => 720,
            'emailNotifications' => true, 'incidentAlerts' => true,
        ];

        $resellerId = $request->session()->get('reseller_id');

        // Ensure default packages and resellers exist if database is fresh
        if (Package::count() === 0) {
            Package::create(['name' => 'TV/Movie & On Demand', 'description' => 'One month subscription', 'duration_days' => 30, 'price' => 20.00, 'status' => 'active']);
            Package::create(['name' => 'Sports & Entertainment', 'description' => 'Premium sports networks + general entertainment', 'duration_days' => 30, 'price' => 17.99, 'status' => 'active']);
            Package::create(['name' => 'Basic Cable', 'description' => 'Essential national and regional channels', 'duration_days' => 30, 'price' => 9.99, 'status' => 'active']);
        }

        if (ContentCategory::count() === 0) {
            ContentCategory::create(['name' => 'US | Entertainment', 'description' => 'Major US national entertainment networks and comedy channels', 'content_count' => 12]);
            ContentCategory::create(['name' => 'US | News & Networks', 'description' => '24/7 breaking news, weather, and business networks', 'content_count' => 8]);
            ContentCategory::create(['name' => 'US | Sports & Live Events', 'description' => 'Live sports, college games, PPV, and sports analysis', 'content_count' => 15]);
            ContentCategory::create(['name' => 'Movies | 4K & HD Releases', 'description' => 'Blockbuster cinema, 4K UHD, and recent theatrical releases', 'content_count' => 24]);
            ContentCategory::create(['name' => 'Series | Top Rated TV', 'description' => 'Binge-worthy premium drama, comedy, and sci-fi series', 'content_count' => 18]);
            ContentCategory::create(['name' => 'Kids & Family', 'description' => 'Cartoons, animated movies, and family-friendly programming', 'content_count' => 10]);
            ContentCategory::create(['name' => 'UK & International', 'description' => 'British and European live television networks', 'content_count' => 6]);
        }

        if (ContentItem::count() === 0) {
            $defaultItems = [
                ['name' => 'ABC News HD', 'content_type' => 'live_tv', 'category' => 'US | News & Networks', 'country' => 'United States', 'source' => 'Primary origin', 'status' => 'active'],
                ['name' => 'CBS Sports Network', 'content_type' => 'live_tv', 'category' => 'US | Sports & Live Events', 'country' => 'United States', 'source' => 'Primary origin', 'status' => 'active'],
                ['name' => 'ESPN HD', 'content_type' => 'live_tv', 'category' => 'US | Sports & Live Events', 'country' => 'United States', 'source' => 'Primary origin', 'status' => 'active'],
                ['name' => 'HBO East HD', 'content_type' => 'live_tv', 'category' => 'US | Entertainment', 'country' => 'United States', 'source' => 'Primary origin', 'status' => 'active'],
                ['name' => 'CNN International', 'content_type' => 'live_tv', 'category' => 'US | News & Networks', 'country' => 'United States', 'source' => 'Primary origin', 'status' => 'active'],
                ['name' => 'FOX HD', 'content_type' => 'live_tv', 'category' => 'US | Entertainment', 'country' => 'United States', 'source' => 'Primary origin', 'status' => 'active'],
                ['name' => 'NBC HD', 'content_type' => 'live_tv', 'category' => 'US | Entertainment', 'country' => 'United States', 'source' => 'Primary origin', 'status' => 'active'],
                ['name' => 'Sky Sports Main Event', 'content_type' => 'live_tv', 'category' => 'UK & International', 'country' => 'United Kingdom', 'source' => 'Primary origin', 'status' => 'active'],
                ['name' => 'Inception (2010)', 'content_type' => 'movie', 'category' => 'Movies | 4K & HD Releases', 'country' => 'United States', 'source' => 'VOD library', 'status' => 'active'],
                ['name' => 'The Dark Knight (2008)', 'content_type' => 'movie', 'category' => 'Movies | 4K & HD Releases', 'country' => 'United States', 'source' => 'VOD library', 'status' => 'active'],
                ['name' => 'Interstellar (2014)', 'content_type' => 'movie', 'category' => 'Movies | 4K & HD Releases', 'country' => 'United States', 'source' => 'VOD library', 'status' => 'active'],
                ['name' => 'Dune: Part Two (2024)', 'content_type' => 'movie', 'category' => 'Movies | 4K & HD Releases', 'country' => 'United States', 'source' => 'VOD library', 'status' => 'active'],
                ['name' => 'Gladiator II (2024)', 'content_type' => 'movie', 'category' => 'Movies | 4K & HD Releases', 'country' => 'United States', 'source' => 'VOD library', 'status' => 'active'],
                ['name' => 'Breaking Bad (Complete)', 'content_type' => 'series', 'category' => 'Series | Top Rated TV', 'country' => 'United States', 'source' => 'Series VOD', 'status' => 'active'],
                ['name' => 'Game of Thrones (S1-S8)', 'content_type' => 'series', 'category' => 'Series | Top Rated TV', 'country' => 'United States', 'source' => 'Series VOD', 'status' => 'active'],
                ['name' => 'Succession (S1-S4)', 'content_type' => 'series', 'category' => 'Series | Top Rated TV', 'country' => 'United States', 'source' => 'Series VOD', 'status' => 'active'],
                ['name' => 'Stranger Things', 'content_type' => 'series', 'category' => 'Series | Top Rated TV', 'country' => 'United States', 'source' => 'Series VOD', 'status' => 'active'],
            ];
            foreach ($defaultItems as $dItem) {
                ContentItem::create($dItem);
            }
        }

        $allPackages = Package::all();
        $defaultPackage = Package::where('name', 'like', '%TV%')->orWhere('name', 'like', '%Demand%')->first() ?: $allPackages->first();

        $allResellers = Reseller::all();
        if ($allResellers->isEmpty()) {
            Reseller::create(['name' => 'Apex Stream Partners', 'email' => 'partners@apexstream.net', 'capacity' => 250, 'credits' => 1500, 'status' => 'active']);
            Reseller::create(['name' => 'Nova Media Group', 'email' => 'admin@novamedia.org', 'capacity' => 100, 'credits' => 650, 'status' => 'active']);
            $allResellers = Reseller::all();
        }

        $resellerArray = $allResellers->values()->all();

        // Ensure all subscribers have reseller, package, and expiration date matching the package duration
        if (Subscriber::whereNull('expires_at')->orWhereNull('reseller_id')->orWhereNull('package_id')->exists()) {
            $unassignedSubs = Subscriber::whereNull('expires_at')->orWhereNull('reseller_id')->orWhereNull('package_id')->get();
            foreach ($unassignedSubs as $index => $sub) {
                $changed = false;
                if (empty($sub->reseller_id) && count($resellerArray) > 0) {
                    $sub->reseller_id = $resellerArray[$index % count($resellerArray)]->id;
                    $changed = true;
                }
                if (empty($sub->package_id) && $defaultPackage) {
                    $sub->package_id = $defaultPackage->id;
                    $changed = true;
                }
                $assignedPkg = $sub->package_id ? Package::find($sub->package_id) : $defaultPackage;
                $pkgDays = $assignedPkg ? ($assignedPkg->duration_days ?: 30) : 30;
                if (empty($sub->expires_at)) {
                    $sub->expires_at = now()->addDays($pkgDays);
                    $changed = true;
                }
                if ($changed) {
                    $sub->save();
                }
            }
        }

        $usersQuery = Subscriber::leftJoin('packages', 'packages.id', '=', 'subscribers.package_id')
            ->leftJoin('user_groups', 'user_groups.id', '=', 'subscribers.group_id')
            ->leftJoin('resellers', 'resellers.id', '=', 'subscribers.reseller_id')
            ->select(
                'subscribers.*',
                'subscribers.reseller_id as resellerId',
                'subscribers.expires_at as expiresAt',
                'subscribers.package_id as packageId',
                'subscribers.group_id as groupId',
                'packages.name as packageName',
                'user_groups.name as groupName',
                'resellers.name as resellerName'
            );

        $txQuery = CreditTransaction::leftJoin('resellers', 'resellers.id', '=', 'credit_transactions.reseller_id')
            ->select('credit_transactions.*', 'resellers.name as resellerName');

        if ($resellerId) {
            $usersQuery->where('subscribers.reseller_id', $resellerId);
            $txQuery->where('credit_transactions.reseller_id', $resellerId);
        }

        $users = $usersQuery->orderBy('subscribers.created_at', 'desc')->get()->map(function ($sub) {
            $sub->resellerId = $sub->reseller_id;
            $sub->expiresAt = $sub->expires_at ? (is_string($sub->expires_at) ? $sub->expires_at : $sub->expires_at->toIso8601String()) : null;
            $sub->packageId = $sub->package_id;
            $sub->groupId = $sub->group_id;
            $sub->maxConnections = (int) ($sub->max_connections ?: 1);
            if (empty($sub->resellerName) && ! empty($sub->reseller_id)) {
                $sub->resellerName = Reseller::find($sub->reseller_id)?->name;
            }
            if (empty($sub->packageName) && ! empty($sub->package_id)) {
                $sub->packageName = Package::find($sub->package_id)?->name;
            }
            if (empty($sub->groupName) && ! empty($sub->group_id)) {
                $sub->groupName = UserGroup::find($sub->group_id)?->name;
            }
            if (! empty($sub->raw_password)) {
                $sub->password = $sub->raw_password;
            }

            return $sub;
        });
        $transactions = $txQuery->orderBy('credit_transactions.created_at', 'desc')->limit(100)->get();

        if ($resellerId) {
            $currentReseller = Reseller::find($resellerId);
            $activeSubscribers = Subscriber::where('reseller_id', $resellerId)->where('status', 'active')->count();
            $availableCredits = $currentReseller ? $currentReseller->credits : 0;
            $liveChannels = ContentItem::where('content_type', 'live_tv')->where('status', 'active')->count();
            $resellerAccounts = 0;
            // Infrastructure counts are for master operators only.
            $operationalServers = 0;
            $totalServers = 0;
            $activeSources = 0;
            $resellers = collect();
            // Resellers never receive provider infrastructure or upstream URLs (they can carry credentials).
            $content = ContentItem::orderBy('created_at', 'desc')->get()->makeHidden(['stream_url', 'streamUrl', 'source']);
            $servers = collect();
            $sources = collect();
            $categories = ContentCategory::orderBy('created_at', 'desc')->get();
            $epg = EpgSchedule::orderBy('starts_at', 'asc')->get();
            $integrations = collect();
            $invoices = collect();
            $supportRequests = collect();
            $groups = UserGroup::withCount('subscribers as member_count')->orderBy('created_at', 'desc')->get();
            $packages = Package::orderBy('created_at', 'desc')->get();
        } else {
            $activeSubscribers = Subscriber::where('status', 'active')->count();
            $issued = CreditTransaction::where('direction', 'issued')->sum('amount');
            $used = CreditTransaction::whereIn('direction', ['transferred', 'used'])->sum('amount');
            $availableCredits = $issued - $used;
            $liveChannels = ContentItem::where('content_type', 'live_tv')->where('status', 'active')->count();
            $resellerAccounts = Reseller::where('status', 'active')->count();
            // Health comes from real provider-line checks; the legacy Server rows (statuses typed by hand)
            // are only used while no provider line exists.
            if (ProviderLine::where('enabled', true)->exists()) {
                $operationalServers = ProviderLine::where('enabled', true)->where('health_status', ProviderLine::HEALTH_HEALTHY)->count();
                $totalServers = ProviderLine::where('enabled', true)->count();
            } else {
                $operationalServers = Server::where('status', 'operational')->count();
                $totalServers = Server::count();
            }
            $activeSources = StreamSource::where('status', 'active')->count();
            $groups = UserGroup::withCount('subscribers as member_count')->orderBy('created_at', 'desc')->get();
            $packages = Package::orderBy('created_at', 'desc')->get();
            $resellers = Reseller::withCount('subscribers as userCount')->orderBy('created_at', 'desc')->get();
            $content = ContentItem::orderBy('created_at', 'desc')->get();
            $servers = Server::orderBy('created_at', 'desc')->get();
            $sources = StreamSource::orderBy('created_at', 'desc')->get();
            $categories = ContentCategory::orderBy('created_at', 'desc')->get();
            $epg = EpgSchedule::orderBy('starts_at', 'asc')->get();
            $integrations = ConsoleIntegration::orderBy('id', 'asc')->get();
            $invoices = BillingInvoice::orderBy('issued_at', 'desc')->get();
            $supportRequests = SupportRequest::orderBy('created_at', 'desc')->limit(10)->get();
        }

        $activityQuery = ActivityLog::orderBy('created_at', 'desc');
        if ($resellerId) {
            $activityQuery->where(fn ($q) => $q->whereNull('entity_type')->orWhereNotIn('entity_type', self::INFRASTRUCTURE_ENTITIES));
        }
        $activity = $activityQuery->limit(50)->get();

        // Simplify activity trend for now
        $activityTrend = [];

        return response()->json([
            'settings' => $settings,
            'users' => $users,
            'groups' => $groups,
            'packages' => $packages,
            'resellers' => $resellers,
            'content' => $content,
            'servers' => $servers,
            'sources' => $sources,
            'categories' => $categories,
            'liveCatalogCategories' => XtreamCodeController::getLiveCatalogCategories(),
            'epg' => $epg,
            'transactions' => $transactions,
            'activity' => $activity,
            'integrations' => $integrations,
            'invoices' => $invoices,
            'supportRequests' => $supportRequests,
            'activityTrend' => $activityTrend,
            'summary' => [
                'activeSubscribers' => $activeSubscribers,
                'liveChannels' => $liveChannels,
                'resellerAccounts' => $resellerAccounts,
                'operationalServers' => $operationalServers,
                'totalServers' => $totalServers,
                'activeSources' => $activeSources,
                'healthPercent' => $totalServers > 0 ? round(($operationalServers / $totalServers) * 100) : 0,
                'availableCredits' => $availableCredits,
            ],
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function activity(Request $request)
    {
        $query = ActivityLog::query();
        if ($request->session()->get('reseller_id')) {
            // Provider infrastructure events are for master operators only.
            $query->where(fn ($q) => $q->whereNull('entity_type')->orWhereNotIn('entity_type', self::INFRASTRUCTURE_ENTITIES));
        }

        $scope = in_array($request->scope, ['user', 'reseller', 'stream', 'all']) ? $request->scope : 'all';
        if ($scope === 'user') {
            $query->where(fn ($q) => $q->where('entity_type', 'user')->orWhere('event_type', 'like', 'user.%'));
        }
        if ($scope === 'reseller') {
            $query->where(fn ($q) => $q->whereIn('entity_type', ['reseller', 'credits'])->orWhere('event_type', 'like', 'reseller.%')->orWhere('event_type', 'like', 'credits.%'));
        }
        if ($scope === 'stream') {
            $query->where(fn ($q) => $q->whereIn('entity_type', ['source', 'server'])->orWhere('event_type', 'like', '%stream%')->orWhere('event_type', 'like', '%source%')->orWhere('event_type', 'like', '%server%'));
        }

        if ($request->q) {
            $q = $request->q;
            $query->where(fn ($b) => $b->where('message', 'like', "%{$q}%")->orWhere('event_type', 'like', "%{$q}%")->orWhere('entity_type', 'like', "%{$q}%"));
        }

        if ($request->eventType) {
            $query->where('event_type', $request->eventType);
        }
        if ($request->from) {
            $query->where('created_at', '>=', $request->from);
        }
        if ($request->to) {
            $query->where('created_at', '<', date('Y-m-d', strtotime($request->to.' + 1 day')));
        }

        $pageSize = min(50, max(5, (int) $request->input('pageSize', 10)));
        $paginator = $query->orderBy('created_at', 'desc')->paginate($pageSize);

        return response()->json([
            'items' => $paginator->items(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'pageSize' => $paginator->perPage(),
            'hasMore' => $paginator->hasMorePages(),
        ]);
    }

    public function settings()
    {
        return response()->json(['settings' => ConsoleSetting::first()]);
    }

    public function updateSettings(Request $request)
    {
        $settings = ConsoleSetting::first();
        if (! $settings) {
            $settings = new ConsoleSetting;
        }

        if ($request->has('consoleName')) {
            $settings->console_name = $request->consoleName;
        }
        if ($request->has('timezone')) {
            $settings->timezone = $request->timezone;
        }
        if ($request->has('operationalAlerts')) {
            $settings->operational_alerts = (bool) $request->operationalAlerts;
        }
        if ($request->has('sessionTimeoutMinutes')) {
            $settings->session_timeout_minutes = (int) $request->sessionTimeoutMinutes;
        }
        if ($request->has('emailNotifications')) {
            $settings->email_notifications = (bool) $request->emailNotifications;
        }
        if ($request->has('incidentAlerts')) {
            $settings->incident_alerts = (bool) $request->incidentAlerts;
        }

        $settings->save();

        ActivityLog::create([
            'event_type' => 'settings.updated',
            'message' => 'Console settings updated.',
            'entity_type' => 'settings',
            'entity_id' => $settings->id,
        ]);

        return response()->json(['settings' => $settings]);
    }
}
