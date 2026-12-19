<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\SavedView;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

class SavedViewController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'route_name' => ['required', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:80'],
            'query' => ['nullable', 'array'],
        ]);

        $route = Route::getRoutes()->getByName($data['route_name']);
        // Only list pages (app.*.index, GET) may carry saved views.
        if (! $route || ! str_starts_with($data['route_name'], 'app.') || ! str_ends_with($data['route_name'], '.index') || ! in_array('GET', $route->methods(), true)) {
            throw ValidationException::withMessages(['route_name' => __('Views can only be saved on list pages.')]);
        }

        $query = collect((array) ($data['query'] ?? []))
            ->except(SavedView::IGNORED_PARAMS)
            ->filter(fn ($v) => is_scalar($v) ? (string) $v !== '' : ! empty($v))
            ->all();

        if ($query === []) {
            return back()->withErrors(['name' => __('Apply at least one filter or search before saving a view.')]);
        }

        $user = $request->user();
        $view = SavedView::updateOrCreate(
            ['company_id' => $user->company_id, 'user_id' => $user->id, 'route_name' => $data['route_name'], 'name' => $data['name']],
            ['query' => $query],
        );

        return redirect($view->url())->with('status', __('View ":name" saved.', ['name' => $view->name]));
    }

    public function destroy(Request $request, SavedView $savedView)
    {
        abort_unless($savedView->user_id === $request->user()->id, 404);

        $savedView->delete();

        return back()->with('status', __('Saved view deleted.'));
    }
}
