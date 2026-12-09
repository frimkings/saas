@extends('blog.layout')

@section('title', $post['title'])
@section('description', $post['description'])
@section('og_type', 'article')
@section('og_image', url($post['image']))

@push('styles')
<style>
    .article{font-size:17px}
    .article h2{font-size:24px;line-height:1.3;color:var(--ink);margin:40px 0 10px}
    .article p{margin:0 0 18px}
    .article ul,.article ol{padding-left:24px;margin:0 0 18px}
    .article li{margin-bottom:8px}
    .article > p:first-child{background:#fff;border:1px solid var(--line);border-left:4px solid var(--teal);border-radius:10px;padding:12px 16px;font-size:15px}
    .article code{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.88em;background:#eef2f7;border-radius:5px;padding:2px 5px}
    .article pre{background:#0f172a;color:#e2e8f0;border-radius:12px;padding:16px 18px;overflow-x:auto;margin:0 0 20px;font-size:14px;line-height:1.6}
    .article pre code{background:none;padding:0;color:inherit;font-size:inherit}
    .article img{display:block;max-width:100%;height:auto;border:1px solid var(--line);border-radius:12px;margin:8px 0 24px;box-shadow:0 8px 24px rgba(15,23,42,.08)}
    .article table{border-collapse:collapse;width:100%;margin:0 0 20px;font-size:15px;background:#fff;border-radius:10px;overflow:hidden}
    .article th,.article td{border:1px solid var(--line);padding:9px 12px;text-align:left}
    .article th{background:#f1f5f9;color:var(--ink)}
    .back{display:inline-block;margin-top:24px;font-weight:700;text-decoration:none}
</style>
@endpush

@section('hero')
    <h1>{{ $post['title'] }}</h1>
    <p>{{ \Illuminate\Support\Carbon::parse($post['date'])->format('j F Y') }} · {{ $post['author'] }}</p>
@endsection

@section('content')
    <article class="article">
        {!! $html !!}
    </article>
    <a class="back" href="{{ route('blog.index') }}">← All posts</a>
@endsection
