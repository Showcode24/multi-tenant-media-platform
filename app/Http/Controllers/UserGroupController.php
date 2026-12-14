<?php

namespace App\Http\Controllers;

use App\Models\UserGroup;
use Illuminate\Http\Request;

class UserGroupController extends Controller
{
    public function index()
    {
        return response()->json(['items' => UserGroup::orderBy('created_at', 'desc')->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->all();
        if (isset($data['categories']) && is_string($data['categories'])) {
            $data['categories'] = json_decode($data['categories'], true) ?: [];
        }
        $item = UserGroup::create($data);

        return response()->json(['item' => $item], 201);
    }

    public function update(Request $request, $id)
    {
        $item = UserGroup::findOrFail($id);
        $data = $request->all();
        if (isset($data['categories']) && is_string($data['categories'])) {
            $data['categories'] = json_decode($data['categories'], true) ?: [];
        }
        $item->update($data);

        return response()->json(['item' => $item]);
    }

    public function destroy($id)
    {
        UserGroup::findOrFail($id)->delete();

        return response()->noContent();
    }
}
