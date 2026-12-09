<?php

namespace App\Http\Controllers;

use Illuminate\Support\Str;

/**
 * The public blog (hosted only) at /blog. Each post is a Markdown file in resources/posts,
 * listed in POSTS below; to add one, drop in the file and add its entry (newest first).
 */
class BlogController extends Controller
{
    private const POSTS = [
        'running-a-multi-clinic-saas-on-laravel-cloud' => [
            'title' => 'Running a Multi-Clinic SaaS on Laravel Cloud Without Paying for Idle Hours',
            'description' => 'How an optometrist in Ghana runs eye clinic software for 15 clinics on Laravel Cloud, and makes the app, database and queue sleep while clinics are closed.',
            'date' => '2026-12-09',
            'author' => 'Kingsford Osei Frimpong',
            'image' => '/images/blog/cloud-canvas-app-and-database-asleep.jpg',
        ],
    ];

    // Product and pricing links for Laravel get rel="sponsored" (Laravel Cloud Writer Program rules).
    private const SPONSORED = ['https://laravel.com/cloud/pricing'];

    public function index()
    {
        abort_unless(config('tenancy.enabled'), 404);

        $posts = collect(self::POSTS)->map(fn ($post, $slug) => $post + ['slug' => $slug]);

        return view('blog.index', ['posts' => $posts, 'brand' => $this->brand()]);
    }

    public function show(string $slug)
    {
        abort_unless(config('tenancy.enabled'), 404);
        abort_unless(isset(self::POSTS[$slug]), 404);

        $file = resource_path("posts/{$slug}.md");
        abort_unless(is_file($file), 404);

        $html = Str::markdown(file_get_contents($file), [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        foreach (self::SPONSORED as $url) {
            $html = str_replace('href="'.$url.'"', 'href="'.$url.'" rel="sponsored"', $html);
        }
        // Other outside links open normally but don't pass the referrer.
        $html = preg_replace('/<a href="(https?:\/\/(?!app\.visionspacegh\.com)[^"]+)"(?! rel)/', '<a href="$1" rel="noopener"', $html);
        // Images load lazily and keep their size on narrow screens.
        $html = str_replace('<img ', '<img loading="lazy" ', $html);

        return view('blog.show', [
            'post' => self::POSTS[$slug] + ['slug' => $slug],
            'html' => $html,
            'brand' => $this->brand(),
        ]);
    }

    private function brand(): string
    {
        try {
            $name = \App\Models\PlatformSetting::support()['name'] ?? null;
        } catch (\Throwable) {
            $name = null;
        }

        return $name ?: config('app.name');
    }
}
