<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Book::latest()->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'external_id' => ['nullable', 'string', 'max:255', 'unique:books,external_id'],
            'title' => ['required', 'string', 'max:255'],
            'author_name' => ['nullable', 'string', 'max:255'],
            'first_publish_year' => ['nullable', 'integer', 'min:0', 'max:2100'],
        ]);

        // synced_at = waktu penulisan terakhir, selalu dari server.
        $book = Book::create($validated + ['synced_at' => now()]);

        return response()->json([
            'message' => 'Buku berhasil ditambahkan.',
            'data' => $book,
        ], 201);
    }

    public function show(Book $book): JsonResponse
    {
        return response()->json([
            'data' => $book,
        ]);
    }

    public function update(Request $request, Book $book): JsonResponse
    {
        $validated = $request->validate([
            'external_id' => ['nullable', 'string', 'max:255', 'unique:books,external_id,' . $book->id],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'author_name' => ['nullable', 'string', 'max:255'],
            'first_publish_year' => ['nullable', 'integer', 'min:0', 'max:2100'],
        ]);

        $book->fill($validated);

        // Hanya perubahan nyata yang dihitung sebagai penulisan baru.
        if ($book->isDirty()) {
            $book->synced_at = now();
            $book->save();
        }

        return response()->json([
            'message' => 'Buku berhasil diperbarui.',
            'data' => $book->fresh(),
        ]);
    }

    public function destroy(Book $book): JsonResponse
    {
        $book->delete();

        return response()->json([
            'message' => 'Buku berhasil dihapus.',
        ]);
    }
}