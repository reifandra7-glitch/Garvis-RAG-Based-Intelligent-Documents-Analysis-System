@extends('layouts.app')

@section('title', 'Kelola Model LLM')

@section('content')
    <div class="h-full overflow-y-auto rounded-2xl bg-white p-5 shadow-sm sm:p-7"
        x-data="modelAdmin({ pullUrl: @js(route('admin.models.pull')), pullsUrl: @js(route('admin.models.pulls')), cancelUrl: @js(route('admin.models.pull.cancel')) })"
        x-init="init()">
        <div class="mb-5">
            <h1 class="text-lg font-semibold text-slate-900">Kelola Model LLM</h1>
            <p class="mt-1 text-sm text-slate-500">
                Model berjalan lokal lewat Ollama. Model yang aktif langsung muncul di pilihan model pengguna.
            </p>
        </div>

        @if ($warning)
            <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">{{ $warning }}
            </div>
        @endif

        <div x-show="error" x-cloak x-text="error"
            class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"></div>
        <div x-show="notice" x-cloak x-text="notice"
            class="mb-4 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700"></div>

        {{-- Tambah model --}}
        <div class="mb-6 rounded-xl border border-slate-200 p-4">
            <label for="new-model" class="text-sm font-medium text-slate-800">Tambah model dari Ollama</label>
            <div class="mt-2 flex flex-col gap-2 sm:flex-row">
                <input id="new-model" type="text" x-model="newName" @keydown.enter.prevent="pull()"
                    placeholder="contoh: qwen2.5:3b"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none">
                <button type="button" @click="pull()" :disabled="busy || !newName.trim()"
                    class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50">
                    Unduh &amp; tambahkan
                </button>
            </div>
            <p class="mt-2 text-xs text-slate-500">
                Membutuhkan internet dan ruang disk beberapa GB. Hanya satu unduhan pada satu waktu.
            </p>

            <template x-for="p in pulls" :key="p.name">
                <div class="mt-3 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <span class="font-mono text-xs" x-text="p.name"></span>
                        <div class="flex items-center gap-2">
                            <span class="text-xs text-slate-600"
                                x-text="p.status === 'error' ? 'Gagal' : (p.status === 'cancelled' ? 'Dibatalkan' : (p.percent + '% - ' + p.message))"></span>
                            <button type="button" x-show="p.status === 'downloading'" @click="cancelPull(p.name)"
                                :disabled="cancelling === p.name"
                                class="rounded-lg border border-red-200 px-2.5 py-1 text-xs font-medium text-red-700 transition hover:bg-red-50 disabled:opacity-50">
                                <span x-text="cancelling === p.name ? 'Membatalkan…' : 'Batalkan'"></span>
                            </button>
                        </div>
                    </div>
                    <div x-show="p.status === 'downloading'" class="mt-1 h-2 overflow-hidden rounded-full bg-slate-200">
                        <div class="h-full rounded-full bg-indigo-600 transition-all" :style="'width:' + p.percent + '%'">
                        </div>
                    </div>
                    <p x-show="p.status === 'error'" x-text="p.error" class="mt-1 text-xs text-red-600"></p>
                </div>
            </template>
        </div>

        {{-- Daftar model --}}
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-slate-200 text-xs uppercase text-slate-500">
                    <tr>
                        <th class="py-2 pr-3">Nama tampilan</th>
                        <th class="py-2 pr-3">Model Ollama</th>
                        <th class="py-2 pr-3">Ukuran</th>
                        <th class="py-2 pr-3">Status</th>
                        <th class="py-2 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($models as $m)
                        <tr>
                            <td class="py-2 pr-3">
                                <input type="text" value="{{ $m['display_name'] }}" maxlength="100"
                                    @change="act(@js(route('admin.models.update', $m['id'])), 'PATCH', { display_name: $event.target.value })"
                                    class="w-full min-w-[10rem] rounded border border-transparent px-2 py-1 hover:border-slate-300 focus:border-indigo-500 focus:outline-none">
                            </td>
                            <td class="py-2 pr-3 font-mono text-xs">{{ $m['name'] }}</td>
                            <td class="py-2 pr-3 text-slate-600">{{ $m['size'] ?? '-' }}</td>
                            <td class="py-2 pr-3">
                                @if (!$m['installed'])
                                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">Belum
                                        terpasang</span>
                                @elseif ($m['is_active'])
                                    <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs text-green-700">Aktif</span>
                                @else
                                    <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-700">Nonaktif</span>
                                @endif
                                @if ($m['is_default'])
                                    <span class="ml-1 rounded-full bg-indigo-100 px-2 py-0.5 text-xs text-indigo-700">Default</span>
                                @endif
                            </td>
                            <td class="py-2 text-right">
                                <div class="flex flex-wrap justify-end gap-1.5">
                                    @if ($m['installed'])
                                        <button type="button" @click="act(@js(route('admin.models.toggle', $m['id'])), 'POST')"
                                            class="rounded border border-slate-300 px-2 py-1 text-xs hover:bg-slate-50">
                                            {{ $m['is_active'] ? 'Nonaktifkan' : 'Aktifkan' }}
                                        </button>
                                    @endif
                                    @if ($m['is_active'] && !$m['is_default'])
                                        <button type="button" @click="act(@js(route('admin.models.default', $m['id'])), 'POST')"
                                            class="rounded border border-slate-300 px-2 py-1 text-xs hover:bg-slate-50">
                                            Jadikan default
                                        </button>
                                    @endif
                                    @if (!$m['is_default'])
                                        <button type="button"
                                            @click="remove(@js(route('admin.models.destroy', $m['id'])), @js($m['name']))"
                                            class="rounded border border-red-200 px-2 py-1 text-xs text-red-600 hover:bg-red-50">
                                            Hapus
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="py-6 text-center text-slate-500">
                                Belum ada model. Tambahkan model di atas, atau jalankan <code>ollama pull</code> lalu muat ulang
                                halaman ini.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <script>
        function modelAdmin(cfg) {
            return {
                newName: '',
                busy: false,
                cancelling: null,
                error: '',
                notice: '',
                pulls: [],
                timer: null,
                csrf: document.querySelector('meta[name="csrf-token"]').content,

                async api(url, method = 'GET', body = null) {
                    const res = await fetch(url, {
                        method,
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': this.csrf,
                        },
                        body: body ? JSON.stringify(body) : null,
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok || data.success === false) {
                        throw new Error(data.message || ('Permintaan gagal (HTTP ' + res.status + ').'));
                    }
                    return data;
                },

                async act(url, method, body = null) {
                    this.error = '';
                    try {
                        await this.api(url, method, body);
                        location.reload();
                    } catch (e) {
                        this.error = e.message;
                    }
                },

                async remove(url, name) {
                    if (!confirm('Hapus model "' + name + '" dari Ollama? File model akan dihapus dari komputer ini.')) return;
                    await this.act(url, 'DELETE');
                },

                async pull() {
                    const name = this.newName.trim();
                    if (!name || this.busy) return;
                    this.busy = true;
                    this.error = '';
                    this.notice = '';
                    try {
                        const data = await this.api(cfg.pullUrl, 'POST', { name });
                        this.newName = '';
                        this.pulls = data.pull ? [data.pull] : [];
                        this.schedule();
                    } catch (e) {
                        this.error = e.message;
                    } finally {
                        this.busy = false;
                    }
                },

                async cancelPull(name) {
                    if (!name || this.cancelling) return;
                    this.cancelling = name;
                    this.error = '';
                    try {
                        await this.api(cfg.cancelUrl, 'POST', { name });
                        clearTimeout(this.timer);
                        this.pulls = this.pulls.filter(p => p.name !== name);
                        this.notice = 'Unduhan model "' + name + '" dibatalkan.';
                    } catch (e) {
                        this.error = e.message;
                    } finally {
                        this.cancelling = null;
                    }
                },

                init() { this.refresh(true); },

                schedule() {
                    clearTimeout(this.timer);
                    this.timer = setTimeout(() => this.refresh(), 2000);
                },

                async refresh(initial = false) {
                    try {
                        const data = await this.api(cfg.pullsUrl);
                        const list = data.pulls || [];
                        const wasDownloading = this.pulls.some(p => p.status === 'downloading');
                        const downloading = list.some(p => p.status === 'downloading');

                        this.pulls = list.filter(p => p.status !== 'done' && p.status !== 'cancelled');

                        if (wasDownloading && !downloading && list.some(p => p.status === 'done')) {
                            location.reload();
                            return;
                        }
                        if (downloading) this.schedule();
                    } catch (e) {
                        if (!initial) this.error = e.message;
                    }
                },
            };
        }
    </script>
@endsection