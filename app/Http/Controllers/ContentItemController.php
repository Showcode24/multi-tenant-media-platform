<?php

namespace App\Http\Controllers;

use App\Models\ContentItem;
use Illuminate\Http\Request;

class ContentItemController extends Controller
{
    public function index()
    {
        return response()->json(['items' => ContentItem::orderBy('created_at', 'desc')->get()]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'contentType' => 'nullable|string',
            'content_type' => 'nullable|string',
            'category' => 'nullable|string|max:255',
            'country' => 'nullable|string|max:255',
            'source' => 'nullable|string|max:255',
            'streamUrl' => 'nullable|string|max:500',
            'stream_url' => 'nullable|string|max:500',
            'logoUrl' => 'nullable|string|max:500',
            'logo_url' => 'nullable|string|max:500',
            'status' => 'nullable|string|max:50',
        ]);

        $contentType = $request->input('contentType', $request->input('content_type', 'live_tv'));
        $streamUrl = $request->input('streamUrl', $request->input('stream_url'));
        $source = $request->input('source');
        if (empty($source) || $source === 'Primary origin') {
            $source = $streamUrl ?: 'Primary origin';
        }

        $item = ContentItem::create([
            'name' => trim($request->name),
            'content_type' => $contentType ?: 'live_tv',
            'category' => $request->input('category') ?: 'Entertainment',
            'country' => $request->input('country') ?: 'United States',
            'source' => $source,
            'stream_url' => $streamUrl,
            'logo_url' => $request->input('logoUrl', $request->input('logo_url')),
            'status' => $request->input('status') ?: 'active',
        ]);

        return response()->json(['item' => $item], 201);
    }

    public function update(Request $request, $id)
    {
        $item = ContentItem::findOrFail($id);

        $data = [];
        if ($request->has('name')) {
            $data['name'] = trim($request->name);
        }
        if ($request->has('contentType') || $request->has('content_type')) {
            $data['content_type'] = $request->input('contentType', $request->input('content_type'));
        }
        if ($request->has('category')) {
            $data['category'] = $request->category;
        }
        if ($request->has('country')) {
            $data['country'] = $request->country;
        }
        if ($request->has('source')) {
            $data['source'] = $request->source;
        }
        if ($request->has('streamUrl') || $request->has('stream_url')) {
            $streamUrl = $request->input('streamUrl', $request->input('stream_url'));
            $data['stream_url'] = $streamUrl;
            if (empty($data['source']) || $data['source'] === 'Primary origin') {
                $data['source'] = $streamUrl ?: 'Primary origin';
            }
        }
        if ($request->has('logoUrl') || $request->has('logo_url')) {
            $data['logo_url'] = $request->input('logoUrl', $request->input('logo_url'));
        }
        if ($request->has('status')) {
            $data['status'] = $request->status;
        }

        $item->update($data);

        return response()->json(['item' => $item]);
    }

    public function destroy($id)
    {
        ContentItem::findOrFail($id)->delete();

        return response()->noContent();
    }
}
