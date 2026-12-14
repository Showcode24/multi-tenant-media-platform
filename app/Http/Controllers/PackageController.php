<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Package;
use App\Models\Subscriber;
use Illuminate\Http\Request;

class PackageController extends Controller
{
    public function index()
    {
        return response()->json(['items' => Package::orderBy('created_at', 'desc')->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->only(['name', 'description', 'price', 'status']);
        $data['duration_days'] = (int) ($request->input('durationDays', $request->input('duration_days', 30)));
        if ($request->has('price')) {
            $data['price'] = (float) $request->input('price');
        }
        $package = Package::create($data);
        ActivityLog::create([
            'event_type' => 'package.created',
            'message' => "Package {$package->name} was created.",
            'entity_type' => 'package',
            'entity_id' => $package->id,
        ]);

        return response()->json(['item' => $package], 201);
    }

    public function update(Request $request, $id)
    {
        $package = Package::findOrFail($id);
        $data = $request->only(['name', 'description', 'price', 'status']);
        if ($request->has('durationDays') || $request->has('duration_days')) {
            $data['duration_days'] = (int) ($request->input('durationDays', $request->input('duration_days', 30)));
        }
        if ($request->has('price')) {
            $data['price'] = (float) $request->input('price');
        }
        $package->update($data);
        ActivityLog::create([
            'event_type' => 'package.updated',
            'message' => "Package {$package->name} was updated.",
            'entity_type' => 'package',
            'entity_id' => $package->id,
        ]);

        return response()->json(['item' => $package]);
    }

    public function destroy($id)
    {
        $package = Package::findOrFail($id);
        Subscriber::where('package_id', $package->id)->update(['package_id' => null]);
        $name = $package->name;
        $package->delete();
        ActivityLog::create([
            'event_type' => 'package.deleted',
            'message' => "Package {$name} was removed.",
            'entity_type' => 'package',
            'entity_id' => $id,
        ]);

        return response()->json(['status' => 'success', 'message' => "Package {$name} deleted"]);
    }
}
