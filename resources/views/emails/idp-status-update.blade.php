@extends('emails.layouts.app')

@section('content')
@php
    $reviewStep = preg_match('/^review_step_(\d+)$/', $status, $matches) ? (int) $matches[1] : null;
    $statusDetails = match (true) {
        $status === 'approved' => [
            'title' => 'แผน IDP ของคุณได้รับการอนุมัติแล้ว',
            'body' => 'แผน IDP ของคุณได้รับการอนุมัติครบทุกลำดับแล้ว สามารถติดตามและอัปเดตความคืบหน้ากิจกรรมได้ในระบบ',
            'button' => 'เปิดแผน IDP',
            'tone' => 'success',
        ],
        $status === 'revision_required' => [
            'title' => 'แผน IDP ถูกส่งกลับให้แก้ไข',
            'body' => 'แผน IDP ของคุณถูกส่งกลับให้แก้ไข กรุณาเข้าสู่ระบบเพื่อตรวจสอบความคิดเห็นและปรับปรุงแผน',
            'button' => 'แก้ไขแผน IDP',
            'tone' => 'danger',
        ],
        $reviewStep !== null => [
            'title' => 'แผน IDP ผ่านการอนุมัติและรอลำดับถัดไป',
            'body' => 'แผน IDP ของคุณผ่านการอนุมัติแล้ว และกำลังรอผู้อนุมัติลำดับที่ '.$reviewStep.' พิจารณาต่อ',
            'button' => 'ดูสถานะแผน IDP',
            'tone' => 'primary',
        ],
        default => [
            'title' => 'อัปเดตสถานะแผน IDP',
            'body' => 'มีการอัปเดตสถานะแผน IDP ของคุณ กรุณาเข้าสู่ระบบเพื่อตรวจสอบรายละเอียด',
            'button' => 'ดูสถานะแผน IDP',
            'tone' => 'neutral',
        ],
    };
@endphp

<div class="mail-eyebrow">IDP Status{{ $status === 'approved' ? ' — Approved' : '' }}</div>

<h1>{{ $statusDetails['title'] }}</h1>

<p>เรียน {{ $employee->name }},</p>
<p class="mail-lead">{{ $statusDetails['body'] }}</p>

@include('emails.partials.summary-card', [
    'tone' => $statusDetails['tone'],
    'title' => $status === 'approved' ? 'อนุมัติครบทุกขั้นตอน' : $statusDetails['title'],
    'badge' => match ($status) {
        'approved' => 'APPROVED',
        'revision_required' => 'REVISION REQUIRED',
        default => null,
    },
    'detailLabel' => 'สมรรถนะที่พัฒนา',
    'count' => 1,
    'description' => $competencyName,
])

@if($status === 'approved')
    @include('emails.partials.idp-approved-progress')
    <p>ติดตามแผนและบันทึกความก้าวหน้าของกิจกรรม<br>พร้อมแนบหลักฐานการพัฒนาได้จากหน้าแผน IDP</p>
@endif

@if($status === 'revision_required' && !empty($rejectComment))
<div class="email-alert"><strong>Comment จากผู้อนุมัติ</strong><br>{{ $rejectComment }}</div>
@endif

<p class="email-login-hint">เข้าสู่ระบบด้วยบัญชี KKU เพื่อดูรายละเอียดแผนของคุณ</p>
@include('emails.components.button', ['url' => $actionUrl, 'label' => $statusDetails['button']])
@endsection
