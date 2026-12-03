<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Source: announcement 44/2567, PDF pp. 19–20; 45/2567, PDF pp. 13–14, 17.
        // Correct only the known transcription errors. Keep IDs, scores and frozen round criteria intact.
        $corrections = [
            ['ENG-CC-A03', 'CC', 3,
                'แสดงความคิดเห็นในเชิงปรับปรุงเชิงพัฒนาเมื่อเห็นถึงสิ่งที่ก่อให้เกิดการสูญเปล่า หรือหย่อนประสิทธิภาพในการทำงาน',
                'แสดงความเห็นในเชิงปรับปรุงเชิงพัฒนาเมื่อเห็นถึงสิ่งที่ก่อให้เกิดการสูญเปล่า หรือหย่อนประสิทธิภาพในการทำงาน'],
            ['ENG-CC-A04', 'CC', 3,
                'ประชุม สัมมนาเพื่อรับฟังความคิดเห็นที่หลากหลายของสมาชิกในทีมทุกคนที่จะตัดสินใจ และวางแผน โครงการกิจกรรมต่อไป',
                'ประชุม สัมมนาเพื่อรับฟังความคิดเห็นที่หลากหลายของสมาชิกในทีมทุกคนที่จะตัดสินใจ และวางแผนงาน โครงการกิจกรรมต่อไป'],
            ['ENG-FC2-001', 'FC2', 3,
                'รับฟังความคิดเห็นของสมาชิกในทีม ยอมรับความคิดเห็นที่แตกต่าง และเต็มใจเรียนรู้จากผู้อื่น',
                'รับฟังความเห็นของสมาชิกในทีม ยอมรับความคิดเห็นที่แตกต่าง และเต็มใจเรียนรู้จากผู้อื่น'],
            ['ENG-FC2-002', 'FC2', 3,
                'สามารถให้บริการตามความต้องการของผู้มาขอรับบริการได้ และให้คำแนะนำ เสนอแนวทาง วิธีการ ขั้นตอน ที่เป็นประโยชน์แก่ผู้รับบริการได้',
                'สามารถให้บริการตรงตามความต้องการของผู้มาขอรับบริการได้ และให้คำแนะนำ เสนอแนวทาง วิธีการ ขั้นตอน ที่เป็นประโยชน์แก่ผู้รับบริการได้'],
            ['ENG-FC2-005', 'FC2', 5,
                'สามารถพยากรณ์ หรือสร้างแบบจำลอง เพื่อพยากรณ์หรือคาดการณ์ โดยอ้างอิงจากข้อมูลที่มีอยู่',
                'สามารถพยากรณ์ หรือสร้างแบบจำลอง เพื่อพยากรณ์หรือตีความ โดยอ้างอิงจากข้อมูลที่มีอยู่'],
        ];

        DB::transaction(function () use ($corrections): void {
            foreach ($corrections as [$code, $type, $level, $before, $after]) {
                $levelIds = DB::table('competency_levels')
                    ->join('competencies', 'competencies.id', '=', 'competency_levels.competency_id')
                    ->join('competency_types', 'competency_types.id', '=', 'competencies.competency_type_id')
                    ->where('competencies.code', $code)
                    ->where('competencies.assessment_method', 'faculty')
                    ->where('competency_types.code', $type)
                    ->where('competency_levels.level', $level)
                    ->pluck('competency_levels.id');

                DB::table('comp_level_indicators')->whereIn('competency_level_id', $levelIds)
                    ->where('description', $before)->update(['description' => $after]);
            }
        });
    }

    public function down(): void
    {
        // Data correction: do not restore wording that conflicts with the published announcement.
    }
};
