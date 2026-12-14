<?php

use App\Models\Package;
use App\Models\Reseller;
use App\Models\Subscriber;
use App\Models\UserGroup;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Ensure standard resellers exist
        if (Reseller::count() === 0) {
            Reseller::create(['name' => 'Apex Stream Partners', 'email' => 'partners@apexstream.net', 'capacity' => 250, 'credits' => 1500, 'status' => 'active']);
            Reseller::create(['name' => 'Nova Media Group', 'email' => 'admin@novamedia.org', 'capacity' => 100, 'credits' => 650, 'status' => 'active']);
        }

        // Ensure standard packages exist
        if (Package::count() === 0) {
            Package::create(['name' => 'TV/Movie & On Demand', 'description' => 'One month subscription', 'duration_days' => 30, 'price' => 20.00, 'status' => 'active']);
            Package::create(['name' => 'Sports & Entertainment', 'description' => 'Premium sports networks + general entertainment', 'duration_days' => 30, 'price' => 17.99, 'status' => 'active']);
        }

        $resellers = Reseller::all()->values();
        $packages = Package::all()->values();
        $groups = UserGroup::all()->values();
        $defaultPackage = Package::where('name', 'like', '%TV%')->orWhere('name', 'like', '%Demand%')->first() ?: $packages->first();

        // Backfill any subscribers that have null expires_at, null package_id, or null reseller_id
        $subscribers = Subscriber::all();
        foreach ($subscribers as $index => $sub) {
            $updated = false;

            if (empty($sub->reseller_id) && $resellers->isNotEmpty()) {
                $sub->reseller_id = $resellers[$index % $resellers->count()]->id;
                $updated = true;
            }

            if (empty($sub->package_id) && $defaultPackage) {
                $sub->package_id = $defaultPackage->id;
                $updated = true;
            }

            $assignedPkg = $sub->package_id ? Package::find($sub->package_id) : $defaultPackage;
            $durationDays = $assignedPkg ? ($assignedPkg->duration_days ?: 30) : 30;

            if (empty($sub->expires_at)) {
                $sub->expires_at = now()->addDays($durationDays);
                $updated = true;
            }

            if (empty($sub->group_id) && $groups->isNotEmpty()) {
                $sub->group_id = $groups[$index % $groups->count()]->id;
                $updated = true;
            }

            if ($updated) {
                $sub->save();
            }
        }
    }

    public function down(): void
    {
        // Non-destructive migration
    }
};
