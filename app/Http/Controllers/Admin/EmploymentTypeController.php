<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EmploymentTypeController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name_th' => ['required', 'string', 'max:120'],
            'name_en' => ['nullable', 'string', 'max:120'],
        ], [
            'name_th.required' => 'กรุณากรอกชื่อประเภทพนักงาน',
        ]);

        $exists = DB::table('employment_types')->where('name_th', $data['name_th'])->exists();
        if ($exists) {
            return back()->withErrors(['name_th' => 'มีประเภทพนักงานชื่อนี้อยู่แล้ว']);
        }

        $key = 'custom_'.(Str::slug($data['name_en'] ?? $data['name_th'], '_') ?: 'type').'_'.Str::lower(Str::random(4));

        DB::table('employment_types')->insert([
            'key' => $key,
            'name_th' => $data['name_th'],
            'name_en' => $data['name_en'] ?? null,
            'is_active' => true,
            'sort_order' => ((int) DB::table('employment_types')->max('sort_order')) + 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('success', 'เพิ่มประเภทพนักงานเรียบร้อยแล้ว');
    }
}