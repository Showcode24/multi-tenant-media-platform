<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Server;
use Illuminate\Http\Request;

/**
 * Legacy "servers" records (informational only: nothing in streaming reads them). Kept for API
 * compatibility; real provider capacity and health are managed as Provider Lines.
 */
class ServerController extends Controller
{
    public function index()
    {
        return response()->json(['items' => Server::orderBy('created_at', 'desc')->get()]);
    }

    public function store(Request $request)
    {
        $server = Server::create($this->validated($request, true));
        ActivityLog::create(['event_type' => 'server.created', 'message' => "Server {$server->name} was added.", 'entity_type' => 'server', 'entity_id' => $server->id]);

        return response()->json(['item' => $server], 201);
    }

    public function update(Request $request, $id)
    {
        $server = Server::findOrFail($id);
        $server->update($this->validated($request, false));
        ActivityLog::create(['event_type' => 'server.updated', 'message' => "Server {$server->name} was updated.", 'entity_type' => 'server', 'entity_id' => $server->id]);

        return response()->json(['item' => $server]);
    }

    public function destroy($id)
    {
        $server = Server::findOrFail($id);
        $server->delete();
        ActivityLog::create(['event_type' => 'server.deleted', 'message' => "Server {$server->name} was removed.", 'entity_type' => 'server', 'entity_id' => $id]);

        return response()->noContent();
    }

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$req, 'string', 'max:255'],
            'host' => [$req, 'string', 'max:255'],
            'capacity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'status' => ['sometimes', 'string', 'max:50'],
        ]);
    }
}
