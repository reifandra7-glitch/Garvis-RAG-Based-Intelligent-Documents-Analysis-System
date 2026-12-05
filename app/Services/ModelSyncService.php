<?php

namespace App\Services;

use App\Models\AiModel;
use Illuminate\Support\Facades\DB;

/**
 * Menyamakan tabel ai_models dengan model yang benar-benar terpasang di Ollama.
 *
 * options['installed']      = model ada di Ollama saat sinkronisasi terakhir
 * options['admin_disabled'] = admin sengaja menonaktifkan model ini
 *
 * Keputusan admin (nonaktif, default) TIDAK ditimpa oleh sinkronisasi.
 */
class ModelSyncService
{
    public function sync(array $payload): void
    {
        $remote = collect($payload['models'] ?? []);

        // Jangan mengubah apa pun jika Ollama kebetulan mengembalikan daftar kosong.
        if ($remote->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($remote, $payload) {
            $names = $remote->pluck('name')->all();

            foreach ($remote as $item) {
                $model = AiModel::firstOrNew(['name' => $item['name']]);
                $isNew = !$model->exists;

                $options = (array) ($model->options ?? []);
                $options['installed'] = true;

                $model->display_name = $model->display_name ?: ($item['display_name'] ?? $item['name']);
                $model->provider = 'ollama';
                $model->size = $item['size_human'] ?? $model->size;
                $model->options = $options;
                // Model baru langsung aktif; model lama mengikuti keputusan admin.
                $model->is_active = $isNew ? true : empty($options['admin_disabled']);
                if ($isNew) {
                    $model->is_default = false;
                }
                $model->last_synced_at = now();
                $model->save();
            }

            // Model yang sudah tidak ada di Ollama: tandai belum terpasang.
            AiModel::whereNotIn('name', $names)->get()->each(function (AiModel $m) {
                $options = (array) ($m->options ?? []);
                $options['installed'] = false;
                $m->options = $options;
                $m->is_active = false;
                $m->is_default = false;
                $m->save();
            });

            $this->ensureDefault($payload['default_model'] ?? config('rag.ollama.default_model'));
        });
    }

    private function ensureDefault(?string $preferred): void
    {
        // Pilihan default admin dipertahankan selama modelnya masih aktif.
        if (AiModel::active()->where('is_default', true)->exists()) {
            return;
        }

        AiModel::query()->update(['is_default' => false]);

        $target = ($preferred ? AiModel::active()->where('name', $preferred)->first() : null)
            ?? AiModel::active()->orderBy('name')->first();

        $target?->update(['is_default' => true]);
    }
}