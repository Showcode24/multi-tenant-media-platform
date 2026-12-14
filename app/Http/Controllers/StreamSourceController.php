<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\StreamSource;
use Illuminate\Http\Request;

/**
 * Legacy Stream Sources (informational). Provider accounts are managed as Provider Lines, which store
 * credentials encrypted; a source URL that carries credentials is therefore refused here.
 */
class StreamSourceController extends Controller
{
    public function index()
    {
        return response()->json(['items' => StreamSource::orderBy('created_at', 'desc')->get()]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, true);
        $item = StreamSource::create($data);
        ActivityLog::create(['event_type' => 'source.created', 'message' => "Stream source {$item->name} was added.", 'entity_type' => 'source', 'entity_id' => $item->id]);

        return response()->json(['item' => $item], 201);
    }

    public function update(Request $request, $id)
    {
        $item = StreamSource::findOrFail($id);
        $item->update($this->validated($request, false));
        ActivityLog::create(['event_type' => 'source.updated', 'message' => "Stream source {$item->name} was updated.", 'entity_type' => 'source', 'entity_id' => $item->id]);

        return response()->json(['item' => $item]);
    }

    public function destroy($id)
    {
        $item = StreamSource::findOrFail($id);
        $item->delete();
        ActivityLog::create(['event_type' => 'source.deleted', 'message' => "Stream source {$item->name} was removed.", 'entity_type' => 'source', 'entity_id' => (int) $id]);

        return response()->noContent();
    }

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:255'],
            'url' => [$req, 'string', 'max:2048'],
            'status' => ['sometimes', 'in:active,inactive,disabled'],
        ]);

        if (isset($data['url']) && StreamSource::urlHasCredentials($data['url'])) {
            abort(response()->json([
                'message' => 'Source URLs may not contain provider credentials. Add the provider account under Provider Lines, where credentials are stored encrypted.',
                'errors' => ['url' => ['Credentials are not allowed in a source URL.']],
            ], 422));
        }

        return $data;
    }
}
