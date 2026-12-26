<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TagController extends Controller
{
    public function index()
    {
        $tags = Tag::orderBy('name')->get();
        $counts = DB::table('taggables')->whereIn('tag_id', $tags->pluck('id'))->selectRaw('tag_id, count(*) as c')->groupBy('tag_id')->pluck('c', 'tag_id');

        return view('user.tags.index', compact('tags', 'counts'));
    }

    /** Replace one record's tags from a comma-separated list. */
    public function sync(Request $request, string $type, int $id)
    {
        abort_unless(isset(Tag::TYPES[$type]), 404);
        [$class, $permission] = Tag::TYPES[$type];
        abort_unless($request->user()->hasPermission($permission), 403);

        $record = $class::findOrFail($id);
        $data = $request->validate(['tags' => ['nullable', 'string', 'max:700']]);
        Tag::sync($record, preg_split('/[,،]/u', (string) ($data['tags'] ?? '')) ?: []);

        return back()->with('status', __('Tags saved.'));
    }

    public function update(Request $request, Tag $tag)
    {
        $data = $request->validate(['color' => ['required', 'in:'.implode(',', Tag::COLORS)]]);
        $tag->update($data);

        return back()->with('status', __('Tag updated.'));
    }

    public function destroy(Tag $tag)
    {
        $tag->delete();

        return back()->with('status', __('Tag deleted. It was removed from every record.'));
    }
}
