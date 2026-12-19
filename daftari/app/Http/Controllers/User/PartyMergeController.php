<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Item;
use App\Models\Supplier;
use App\Services\PartyMergeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class PartyMergeController extends Controller
{
    private const TYPES = [
        'client' => ['model' => Client::class, 'label' => 'customers', 'back' => 'app.clients.index'],
        'supplier' => ['model' => Supplier::class, 'label' => 'suppliers', 'back' => 'app.suppliers.index'],
        'item' => ['model' => Item::class, 'label' => 'items', 'back' => 'app.items.index'],
    ];

    public function show(Request $request, string $type, PartyMergeService $service)
    {
        $def = $this->def($type);
        $records = $def['model']::orderBy('name')->get(['id', 'name']);

        $preview = null;
        $source = $request->integer('source');
        $target = $request->integer('target');
        if ($source && $target) {
            try {
                $preview = $service->preview($type, Auth::user()->company, $source, $target) + [
                    'source' => $records->firstWhere('id', $source), 'target' => $records->firstWhere('id', $target),
                ];
            } catch (InvalidArgumentException $e) {
                $request->session()->now('merge_error', $e->getMessage());
            }
        }

        return view('user.merge.show', ['type' => $type, 'def' => $def, 'records' => $records, 'preview' => $preview, 'source' => $source, 'target' => $target]);
    }

    public function merge(Request $request, string $type, PartyMergeService $service)
    {
        $this->def($type);
        $data = $request->validate([
            'source' => ['required', 'integer'],
            'target' => ['required', 'integer', 'different:source'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $service->merge($type, Auth::user()->company, (int) $data['source'], (int) $data['target'], $data['reason']);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['merge' => $e->getMessage()]);
        }

        return redirect()->route(self::TYPES[$type]['back'])->with('status', __('Merged. All records now point to the one you kept.'));
    }

    private function def(string $type): array
    {
        abort_unless(Auth::user()->isOwner() && isset(self::TYPES[$type]), 403);

        return self::TYPES[$type];
    }
}
