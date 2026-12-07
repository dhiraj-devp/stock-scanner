<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administrator Login — Indian Stock Scanner</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <style>
        .login-wrap {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background-color: #f1f5f9;
            padding: 20px;
        }
        .login-box {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            width: 100%;
            max-width: 400px;
            padding: 32px;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
        }
        .login-title {
            font-size: 18px;
            font-weight: 700;
            margin-bottom: 6px;
            color: #0f172a;
        }
        .login-subtitle {
            font-size: 13px;
            color: #64748b;
            margin-bottom: 24px;
        }
    </style>
</head>
<body>
    <div class="login-wrap">
        <div class="login-box">
            <div style="display:flex; align-items:center; gap:8px; margin-bottom:12px;">
                <span class="brand-pill">NSE</span>
                <span style="font-weight:700; font-size:15px; color:#0f172a;">Professional Stock Scanner</span>
            </div>
            <h2 class="login-title">Administrator Sign In</h2>
            <p class="login-subtitle">Enter your credentials to access the market scanning dashboard.</p>

            @if($errors->any())
                <div class="alert alert-error">
                    @foreach($errors->all() as $err)
                        <div>{{ $err }}</div>
                    @endforeach
                </div>
            @endif

            <form action="{{ route('login.post') }}" method="POST">
                @csrf
                <div class="form-group">
                    <label class="form-label" for="email">Admin Email</label>
                    <input type="email" name="email" id="email" class="form-control" value="{{ old('email') }}" required autofocus autocomplete="email">
                </div>

                <div class="form-group">
                    <label class="form-label" for="password">Password</label>
                    <input type="password" name="password" id="password" class="form-control" required autocomplete="current-password">
                </div>

                <div class="form-group" style="margin-bottom:24px;">
                    <label class="form-checkbox">
                        <input type="checkbox" name="remember" value="1">
                        <span>Remember my session</span>
                    </label>
                </div>

                <button type="submit" class="btn btn-primary" style="width:100%; padding:10px;">
                    Sign In to Dashboard
                </button>
            </form>
        </div>
    </div>
</body>
</html>
