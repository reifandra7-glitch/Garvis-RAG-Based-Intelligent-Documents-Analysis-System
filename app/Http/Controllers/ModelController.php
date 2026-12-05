<?php

namespace App\Http\Controllers;

use App\Models\AiModel;
use App\Services\ModelSyncService;
use App\Services\RagClient;
use App\Services\RagException;
use Illuminate\Http\JsonResponse;

class ModelController extends Controller
{
    public function index(RagClient $rag, ModelSyncService $sync): JsonResponse
    {
        $warning = null;

        try {
            $sync->sync($rag->models());
        } catch (RagException $e) {
            // Tampilkan daftar terakhir yang tersimpan.
            $warning = $e->getMessage();
        }

        $models = AiModel::active()->orderByDesc('is_default')->orderBy('display_name')->get();

        return response()->json([
            'success' => true,
            'warning' => $warning,
            'models' => $models->map(fn(AiModel $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'display_name' => $m->display_name,
                'size' => $m->size,
                'is_default' => $m->is_default,
            ])->values(),
        ]);
    }
}