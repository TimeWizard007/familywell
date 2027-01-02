@extends('mail.layout')

@section('content')
    <p style="margin:0 0 14px; font-family:'Geist Mono', 'SF Mono', Menlo, Consolas, monospace; font-size:12px; font-weight:500; letter-spacing:1px; text-transform:uppercase; color:#5E5B4E;">
        FamilyWell
    </p>
    <h1 class="fw-ink" style="margin:0 0 12px; font-family:'Bricolage Grotesque', 'Helvetica Neue', Arial, sans-serif; font-weight:800; font-size:28px; line-height:1.15; letter-spacing:-0.5px; color:#121100; -webkit-text-fill-color:#121100;">
        {{ $heading }}
    </h1>
    <p class="fw-ink" style="margin:0 0 12px; font-family:Inter, -apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:17px; line-height:1.55; color:#2A2918; -webkit-text-fill-color:#2A2918;">
        {{ $relative }}
    </p>
    <p style="margin:0 0 28px; font-family:Inter, -apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:15px; line-height:1.55; color:#5E5B4E;">
        {{ $when }}
    </p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
        <tr>
            <td align="center" class="fw-sun" style="background:#FFDF00; background-image:linear-gradient(#FFDF00,#FFDF00); border:2px solid #121100; border-radius:20px; padding:14px 8px;">
                <a class="fw-ink" href="{{ $url }}" style="font-family:Inter, -apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:16px; font-weight:700; color:#121100; -webkit-text-fill-color:#121100; text-decoration:none;">{{ $open }}</a>
            </td>
        </tr>
    </table>
@endsection

@section('footer')
    {{ $prefs }}
    <a href="{{ $settings_url }}" style="color:#121100;">{{ $settings }}</a>
@endsection
