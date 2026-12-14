<?php

namespace Tests\Feature;

use App\Mail\IdpStatusUpdateMail;
use App\Mail\NewUserDigestMail;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

class EmailPresentationTest extends TestCase
{
    public static function mailClasses(): array
    {
        $classes = [];
        foreach (glob(__DIR__.'/../../app/Mail/*.php') as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $classes[$name] = ['App\\Mail\\'.$name];
        }

        return $classes;
    }

    #[DataProvider('mailClasses')]
    public function test_every_system_mail_renders_the_shared_brand_and_inline_styles(string $class): void
    {
        $user = new User(['name' => 'สมชาย <script>alert(1)</script>', 'email' => 'employee@example.test']);
        $users = [['name' => $user->name, 'email' => $user->email, 'position' => 'วิศวกร']];
        $values = [
            'employee' => $user, 'user' => $user,
            'competencyName' => 'Customer First <script>alert(2)</script>',
            'actionUrl' => 'https://enidp.example.test/dashboard',
            'status' => 'approved', 'achievementStatus' => 'met',
            'comment' => 'ความคิดเห็น', 'rejectComment' => 'กรุณาแก้ไข',
            'topicNames' => ['Customer First'], 'users' => $users,
            'positions' => ['วิศวกร'], 'positionName' => 'วิศวกร',
            'levels' => [['workline' => 'วิชาชีพ', 'job_family' => 'วิศวกร', 'level' => 'ชำนาญการ']],
            'sections' => ['incompleteUsers' => $users, 'missingExpectations' => [],
                'pendingAssessmentUsers' => $users, 'unmappedPositionUsers' => $users,
                'unmappedPositions' => ['วิศวกร']],
            'frequency' => 'hourly', 'subjectText' => 'ทดสอบ', 'title' => 'รายการที่ต้องตรวจสอบ',
            'body' => 'กรุณาตรวจสอบข้อมูล', 'buttonText' => 'เปิดระบบ',
        ];
        $reflection = new ReflectionClass($class);
        $arguments = array_map(fn ($parameter) => $values[$parameter->getName()], $reflection->getConstructor()->getParameters());
        $html = $reflection->newInstanceArgs($arguments)->render();

        $this->assertStringContainsString('ENIDP', $html);
        $this->assertStringNotContainsString('Competency &amp; IDP System', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('@media only screen', $html);
        $xpath = $this->xpath($html);
        $this->assertSame(1, $xpath->query('//img[contains(@class,"email-logo")]')->length);
        $button = $xpath->query('//a[contains(@class,"email-button")]')->item(0);
        $this->assertNotNull($button);
        $this->assertStringContainsString('background: #a22c36', $button->getAttribute('style'));
        $this->assertStringContainsString('http', $button->getAttribute('href'));
    }

    public function test_approved_idp_has_progress_while_returned_idp_preserves_feedback(): void
    {
        $user = new User(['name' => 'สมชาย']);
        $approved = (new IdpStatusUpdateMail($user, 'Customer First', 'approved', 'https://enidp.example.test'))->render();
        $this->assertStringContainsString('อนุมัติครบทุกขั้นตอน', $approved);
        $this->assertSame(1, $this->xpath($approved)->query('//table[contains(@class,"email-progress")]')->length);
        $this->assertSame(0, $this->xpath($approved)->query('//p[contains(@class,"summary-count")]')->length);

        $returned = (new IdpStatusUpdateMail($user, 'Customer First', 'revision_required', 'https://enidp.example.test', '<script>แก้ไข</script>'))->render();
        $this->assertStringContainsString('REVISION REQUIRED', $returned);
        $this->assertStringContainsString('&lt;script&gt;แก้ไข&lt;/script&gt;', $returned);
        $this->assertSame(0, $this->xpath($returned)->query('//table[contains(@class,"email-progress")]')->length);

        $pending = (new IdpStatusUpdateMail($user, 'Customer First', 'review_step_2', 'https://enidp.example.test'))->render();
        $this->assertStringContainsString('ลำดับที่ 2', $pending);
        $this->assertSame(0, $this->xpath($pending)->query('//table[contains(@class,"email-progress")]')->length);
    }

    public function test_single_item_digest_keeps_its_count_and_truncation(): void
    {
        $users = array_fill(0, 8, ['name' => 'สมชาย', 'email' => 'employee@example.test']);
        $html = (new NewUserDigestMail(array_slice($users, 0, 1)))->render();
        $this->assertSame(1, $this->xpath($html)->query('//p[contains(@class,"summary-count")]')->length);
        $this->assertStringContainsString('และอีก 2 รายการ', (new NewUserDigestMail($users))->render());
    }

    public function test_verification_mail_uses_the_same_layout_and_keeps_the_signed_link(): void
    {
        $user = new User(['name' => 'สมชาย']);
        $user->id = 123;
        $user->email = 'employee@example.test';
        $mail = (new VerifyEmail)->toMail($user);
        $this->assertSame('emails.verify-email', $mail->view);
        $this->assertStringContainsString('signature=', $mail->viewData['actionUrl']);
        $html = view($mail->view, $mail->viewData)->render();
        $this->assertStringContainsString('ENIDP', $html);
        $this->assertStringContainsString('ยืนยันอีเมล', $html);
    }

    public function test_sent_mail_embeds_the_png_logo_as_an_inline_attachment(): void
    {
        config(['mail.default' => 'array']);
        $sent = Mail::to('employee@example.test')->send(new IdpStatusUpdateMail(
            new User(['name' => 'สมชาย']), 'Customer First', 'approved', 'https://enidp.example.test',
        ));
        $message = $sent->getSymfonySentMessage()->getOriginalMessage();
        $this->assertStringContainsString('cid:', $message->getHtmlBody());
        $attachments = $message->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertSame('inline', $attachments[0]->getDisposition());
        $this->assertSame('image/png', $attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype());
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($document);
    }
}
