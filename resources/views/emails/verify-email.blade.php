@extends('emails.layouts.app')

@section('content')
<div class="mail-eyebrow">Email Verification</div>
<h1>ยืนยันอีเมลสำหรับ ENIDP</h1>
<p>เรียน {{ $name }},</p>
<p class="mail-lead">กรุณายืนยันอีเมลของคุณโดยกดปุ่มด้านล่าง</p>
<p class="muted-note">หากคุณไม่ได้ร้องขอการยืนยันอีเมล สามารถข้ามอีเมลฉบับนี้ได้</p>
@include('emails.components.button', ['url' => $actionUrl, 'label' => 'ยืนยันอีเมล'])
@endsection
