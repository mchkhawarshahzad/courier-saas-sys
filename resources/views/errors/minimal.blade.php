{{-- Self-contained: no database, session or built assets, so it works when those are the problem. --}}
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>@yield('title')</title>
<style>:root{color-scheme:light dark}body{margin:0;min-height:100vh;display:grid;place-items:center;font:1rem/1.5 system-ui,sans-serif;background:Canvas;color:CanvasText}main{max-width:30rem;padding:2rem;border-top:4px solid #0f4c5c}h1{font-size:1.6rem;margin:0 0 .5rem}p{margin:0 0 1rem}a{color:LinkText}</style></head>
<body><main><h1>@yield('title')</h1><p>@yield('message')</p><a href="/">Go to the start page</a></main></body></html>
