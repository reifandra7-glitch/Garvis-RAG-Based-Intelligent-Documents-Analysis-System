"""Pengelolaan model Ollama untuk halaman admin: unduh (pull) dan hapus.

Unduhan model berukuran GB, jadi dijalankan di thread latar belakang dan progresnya
dibaca lewat list_pulls(). Jalankan Flask dengan SATU proses saja (status unduhan
disimpan di memori, sama seperti indeks FAISS).
"""
from __future__ import annotations

import json
import logging
import re
import threading
import time

import requests

from config import config
from rag_engine import EngineError, InvalidRequest, ModelNotFound, OllamaUnavailable

log = logging.getLogger("garvis.ollama_admin")

_NAME_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._:\-/]{0,127}$")
_KEEP_FINISHED_SECONDS = 600


def _clean_name(name) -> str:
    name = name.strip() if isinstance(name, str) else ""
    if not _NAME_RE.match(name):
        raise InvalidRequest("Nama model tidak valid. Contoh: qwen2.5:3b")
    if "embed" in name.lower():
        raise InvalidRequest("Hanya model chat (LLM) yang dapat dikelola di sini, bukan model embedding.")
    return name


def _error_text(resp: requests.Response) -> str:
    try:
        data = resp.json()
        if isinstance(data, dict) and data.get("error"):
            return str(data["error"])
    except ValueError:
        pass
    return (resp.text or f"HTTP {resp.status_code}")[:200]


def _friendly(exc: Exception) -> str:
    message = str(exc)
    lowered = message.lower()
    if isinstance(exc, requests.exceptions.ConnectionError):
        return f"Ollama tidak dapat dihubungi di {config.OLLAMA_URL}."
    if "file does not exist" in lowered or "not found" in lowered:
        return "Model tidak ditemukan di library Ollama. Periksa nama dan tag-nya."
    return message


class OllamaAdmin:
    def __init__(self) -> None:
        self._lock = threading.Lock()
        self._pulls: dict[str, dict] = {}
        self._cancel_events: dict[str, threading.Event] = {}

    # ------------------------------------------------------------------ unduh
    def start_pull(self, name) -> dict:
        name = _clean_name(name)

        try:
            if not requests.get(f"{config.OLLAMA_URL}/api/tags", timeout=3).ok:
                raise OllamaUnavailable(f"Ollama tidak dapat dihubungi di {config.OLLAMA_URL}.")
        except requests.RequestException as exc:
            raise OllamaUnavailable(f"Ollama tidak dapat dihubungi di {config.OLLAMA_URL}.") from exc

        cancel_event = threading.Event()
        with self._lock:
            if any(p["status"] == "downloading" for p in self._pulls.values()):
                raise EngineError("Masih ada unduhan model yang berjalan. Tunggu atau batalkan terlebih dahulu.", 409)
            state = {
                "name": name, "status": "downloading", "message": "Menghubungi Ollama...",
                "completed": 0, "total": 0, "percent": 0, "error": None, "updated_at": time.time(),
            }
            self._pulls[name] = state
            self._cancel_events[name] = cancel_event

        snapshot = dict(state)  # salin SEBELUM thread berjalan agar status awal konsisten
        threading.Thread(target=self._run_pull, args=(name, state, cancel_event), daemon=True).start()
        return snapshot

    def cancel_pull(self, name) -> dict:
        name = _clean_name(name)
        with self._lock:
            state = self._pulls.get(name)
            ev = self._cancel_events.get(name)
            if not state or state["status"] != "downloading" or not ev:
                raise InvalidRequest(f"Tidak ada unduhan aktif untuk model '{name}'.")
            ev.set()
            state.update(status="cancelled", message="Dibatalkan", error=None, updated_at=time.time())
            return dict(state)

    def _run_pull(self, name: str, state: dict, cancel_event: threading.Event) -> None:
        layers: dict[str, list[int]] = {}
        succeeded = False
        try:
            with requests.post(
                f"{config.OLLAMA_URL}/api/pull",
                json={"model": name, "name": name, "stream": True},
                stream=True,
                timeout=(5, 900),
            ) as resp:
                if resp.status_code != 200:
                    raise RuntimeError(_error_text(resp))

                for raw in resp.iter_lines():
                    if cancel_event.is_set():
                        return
                    if not raw:
                        continue
                    data = json.loads(raw)
                    if data.get("error"):
                        raise RuntimeError(str(data["error"]))

                    status = data.get("status") or ""
                    digest = data.get("digest")
                    total = int(data.get("total") or 0)
                    if digest and total:
                        layers[digest] = [total, int(data.get("completed") or 0)]

                    sum_total = sum(v[0] for v in layers.values())
                    sum_done = sum(v[1] for v in layers.values())
                    if cancel_event.is_set():
                        return
                    state.update(
                        message=status,
                        total=sum_total,
                        completed=sum_done,
                        percent=min(99, round(sum_done * 100 / sum_total)) if sum_total else 0,
                        updated_at=time.time(),
                    )
                    if status == "success":
                        succeeded = True
                        break

            if cancel_event.is_set():
                return
            if not succeeded:
                raise RuntimeError("Unduhan terputus sebelum selesai.")

            state.update(status="done", message="Selesai", percent=100, updated_at=time.time())
            log.info("Model %s selesai diunduh", name)
        except Exception as exc:  # noqa: BLE001 - semua kegagalan harus tampil di halaman admin
            if cancel_event.is_set():
                log.info("Unduhan model %s dibatalkan", name)
                state.update(status="cancelled", message="Dibatalkan", error=None, updated_at=time.time())
                return
            log.warning("Unduhan model %s gagal: %s", name, exc)
            state.update(status="error", error=_friendly(exc), updated_at=time.time())
        finally:
            with self._lock:
                if self._cancel_events.get(name) is cancel_event:
                    self._cancel_events.pop(name, None)

    def list_pulls(self) -> list[dict]:
        now = time.time()
        with self._lock:
            for name in [n for n, p in self._pulls.items()
                         if p["status"] != "downloading" and now - p["updated_at"] > _KEEP_FINISHED_SECONDS]:
                del self._pulls[name]
            return [dict(p) for p in self._pulls.values()]

    # ------------------------------------------------------------------ hapus
    def delete_model(self, name) -> None:
        name = _clean_name(name)

        if name == config.DEFAULT_MODEL:
            raise InvalidRequest(
                "Model ini adalah OLLAMA_DEFAULT_MODEL di .env dan tidak dapat dihapus. Ubah nilai itu terlebih dahulu."
            )
        with self._lock:
            if self._pulls.get(name, {}).get("status") == "downloading":
                raise EngineError("Model ini sedang diunduh.", 409)

        try:
            resp = requests.delete(
                f"{config.OLLAMA_URL}/api/delete", json={"model": name, "name": name}, timeout=30
            )
        except requests.RequestException as exc:
            raise OllamaUnavailable(f"Ollama tidak dapat dihubungi di {config.OLLAMA_URL}.") from exc

        if resp.status_code == 404:
            raise ModelNotFound(f"Model '{name}' tidak ditemukan di Ollama.")
        if resp.status_code != 200:
            raise EngineError(f"Ollama menolak penghapusan: {_error_text(resp)}", 502)

        log.info("Model %s dihapus", name)