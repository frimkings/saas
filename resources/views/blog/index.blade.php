@extends('blog.layout')

@section('title', 'Blog')
@section('description', 'Notes from building eye clinic software in Ghana: what we learned running it for clinics, and how it works under the hood.')

@push('styles')
<style>
    .post{display:block;background:#fff;border:1px solid var(--line);border-radius:16px;padding:22px 24px;margin-bottom:16px;text-decoration:none;color:inherit;box-shadow:0 1px 2px rgba(15,23,42,.04)}
    .post:hover{border-color:var(--teal);box-shadow:0 10px 28px rgba(13,115,119,.12)}
    .post h2{margin:0 0 6px;font-size:21px;line-height:1.3;color:var(--ink)}
    .post p{margin:0 0 10px;color:var(--muted)}
    .post .meta{font-size:13px;font-weight:700;color:var(--teal)}
</style>
@endpush

@section('hero')
    <h1>Blog</h1>
    <p>Notes from building eye clinic software in Ghana.</p>
@endsection

@section('content')
    @forelse ($posts as $post)
        <a class="post" href="{{ route('blog.show', $post['slug']) }}">
            <h2>{{ $post['title'] }}</h2>
            <p>{{ $post['description'] }}</p>
            <span class="meta">{{ \Illuminate\Support\Carbon::parse($post['date'])->format('j F Y') }} · {{ $post['author'] }}</span>
        </a>
    @empty
        <p>No posts yet.</p>
    @endforelse
@endsection
