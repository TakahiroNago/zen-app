<?php

use App\Mail\ContactInquiry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

test('the mailport mailer sends a mailable through the MailPort API', function () {
    Http::fake(['mailport.example/*' => Http::response(['id' => 'msg_01test', 'status' => 'queued'], 202)]);
    config([
        'services.mailport' => ['key' => 'mp_test_secret', 'endpoint' => 'https://mailport.example/api'],
        'mail.from' => ['address' => 'no-reply@example.com', 'name' => 'Example'],
    ]);

    Mail::mailer('mailport')->to('owner@example.com')->send(new ContactInquiry(
        inquiryName: '利用者',
        replyEmail: 'visitor@example.com',
        inquirySubject: 'お問い合わせの件',
        inquiryMessage: '確認したい内容です。',
    ));

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://mailport.example/api/v1/emails'
            && $request->hasHeader('Authorization', 'Bearer mp_test_secret')
            && $request['from'] === 'Example <no-reply@example.com>'
            && $request['to'] === ['owner@example.com']
            && $request['reply_to'] === ['visitor@example.com']
            && str_contains($request['subject'], 'お問い合わせの件')
            && str_contains($request['html'], '確認したい内容です。');
    });
});
