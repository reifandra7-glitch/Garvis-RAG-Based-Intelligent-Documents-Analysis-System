<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiModel;
use App\Services\ModelSyncService;
use App\Services\RagClient;
use App\Services\RagException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ModelAdminController extends Controller
{
    public function index(RagClient $rag, ModelSyncService $sync): View
    {
        $warning = null;

        try {
            $sync->sync($rag->models());
        } catch (RagException $e) {
            $warning = $e->getMessage();
        }

        $models = AiModel::orderByDesc('is_default')
            ->orderByDesc('is_active')
            ->orderBy('display_name')
            ->get()
            ->map(fn(AiModel $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'display_name' => $m->display_name,
                'size' => $m->size,
                'is_active' => $m->is_active,
                'is_default' => $m->is_default,
                'installed' => (bool) data_get($m->options, 'installed', true),
            ])
            ->values();

        return view('admin.models', ['models' => $models, 'warning' => $warning]);
    }

    /** Mulai mengunduh model ke Ollama (berjalan di latar belakang pada Flask). */
    public function pull(Request $request, RagClient $rag): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\-\/]*$/'],
        ]);

        try {
            $result = $rag->pullModel($data['name']);
        } catch (RagException $e) {
            return $this->fail($e);
        }

        return response()->json(['success' => true, 'pull' => $result['pull'] ?? null]);
    }

    /** Batalkan unduhan model yang sedang berjalan. */
    public function cancelPull(Request $request, RagClient $rag): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\-\/]*$/'],
        ]);

        try {
            $result = $rag->cancelPull($data['name']);
        } catch (RagException $e) {
            return $this->fail($e);
        }

        return response()->json(['success' => true, 'pull' => $result['pull'] ?? null]);
    }

    /** Dipolling halaman admin untuk progres unduhan. Setelah selesai, model otomatis terdaftar. */
    public function pulls(RagClient $rag, ModelSyncService $sync): JsonResponse
    {
        try {
            $pulls = $rag->pulls()['pulls'] ?? [];

            if (collect($pulls)->contains(fn($p) => ($p['status'] ?? '') === 'done')) {
                $sync->sync($rag->models());
            }
        } catch (RagException $e) {
            return $this->fail($e);
        }

        return response()->json(['success' => true, 'pulls' => $pulls]);
    }

    public function update(Request $request, AiModel $model): JsonResponse
    {
        $data = $request->validate(['display_name' => ['required', 'string', 'max:100']]);

        $model->update(['display_name' => trim($data['display_name'])]);

        return response()->json(['success' => true]);
    }

    public function toggle(AiModel $model): JsonResponse
    {
        $options = (array) ($model->options ?? []);

        if ($model->is_active) {
            if ($model->is_default) {
                return $this->error('Jadikan model lain sebagai default sebelum menonaktifkan model ini.');
            }

            $options['admin_disabled'] = true;
            $model->update(['is_active' => false, 'options' => $options]);
        } else {
            if (!($options['installed'] ?? false)) {
                return $this->error('Model belum terpasang di Ollama. Unduh terlebih dahulu.');
            }

            unset($options['admin_disabled']);
            $model->update(['is_active' => true, 'options' => $options]);
        }

        return response()->json(['success' => true]);
    }

    public function setDefault(AiModel $model): JsonResponse
    {
        if (!$model->is_active) {
            return $this->error('Aktifkan model terlebih dahulu sebelum menjadikannya default.');
        }

        DB::transaction(function () use ($model) {
            AiModel::query()->update(['is_default' => false]);
            $model->update(['is_default' => true]);
        });

        return response()->json(['success' => true]);
    }

    public function destroy(AiModel $model, RagClient $rag): JsonResponse
    {
        if ($model->is_default) {
            return $this->error('Model default tidak dapat dihapus. Jadikan model lain sebagai default terlebih dahulu.');
        }

        if (data_get($model->options, 'installed', false)) {
            try {
                $rag->deleteModel($model->name);
            } catch (RagException $e) {
                // 404 = sudah tidak ada di Ollama; cukup hapus dari daftar.
                if ($e->httpStatus !== 404) {
                    return $this->fail($e);
                }
            }
        }

        // ai_model_id di histories/queries memakai nullOnDelete, jadi riwayat tetap aman.
        $model->delete();

        return response()->json(['success' => true]);
    }

    private function error(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    private function fail(RagException $e): JsonResponse
    {
        return $this->error($e->getMessage(), $e->httpStatus >= 400 ? $e->httpStatus : 502);
    }
}