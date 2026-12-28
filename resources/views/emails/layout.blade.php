<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title')</title>
    {{-- Darker shades of the site's teal: the logo and white text are hard to read on #4abfbf itself. --}}
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            line-height: 1.6;
            color: #333;
            background-color: #f5f5f5;
            margin: 0;
            padding: 0;
        }
        .container {
            max-width: 600px;
            margin: 0 auto;
            background-color: #ffffff;
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }
        .header {
            background-color: #134e4e;
            background: linear-gradient(135deg, #175a5a 0%, #134e4e 100%);
            border-bottom: 4px solid #a8c84a;
            color: #ffffff;
            padding: 24px;
            text-align: center;
        }
        .logo {
            max-height: 60px;
            margin-bottom: 16px;
        }
        .header h1 {
            margin: 0;
            font-size: 24px;
            font-weight: 600;
        }
        .content {
            padding: 32px;
        }
        .content h2 {
            color: #1c6b6b;
            font-size: 18px;
            margin-top: 0;
            margin-bottom: 16px;
        }
        .success-box {
            background-color: #e6f7f7;
            border-left: 4px solid #4abfbf;
            padding: 16px;
            margin: 20px 0;
            border-radius: 4px;
        }
        .success-box strong {
            color: #175a5a;
        }
        .info-section {
            background-color: #f9f9f9;
            border-left: 4px solid #a8c84a;
            padding: 16px;
            margin: 20px 0;
            border-radius: 4px;
        }
        .cta {
            text-align: center;
            margin: 28px 0;
        }
        .cta-button {
            display: inline-block;
            background-color: #1c6b6b;
            color: #ffffff;
            padding: 14px 32px;
            text-decoration: none;
            border-radius: 4px;
            font-weight: 600;
        }
        .link {
            color: #1c6b6b;
        }
        .text-muted {
            color: #666;
            font-size: 14px;
        }
        .footer {
            background-color: #f5f5f5;
            padding: 24px;
            text-align: center;
            font-size: 12px;
            color: #666;
            border-top: 1px solid #e0e0e0;
        }
        .footer p {
            margin: 0 0 8px 0;
        }
        @yield('styles')
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <img src="{{ asset('favicon-96x96.png') }}" alt="SNA" class="logo">
            <h1>@yield('heading')</h1>
        </div>

        <div class="content">
            @yield('content')
        </div>

        <div class="footer">
            <p><strong>Syndicat National des Aidants (SNA)</strong></p>
            <p>{{ config('app.url') }}</p>
            @yield('footer')
        </div>
    </div>
</body>
</html>
