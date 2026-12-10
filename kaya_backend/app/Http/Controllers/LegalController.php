<?php

namespace App\Http\Controllers;

/**
 * The public Terms and Privacy pages.
 *
 * These exist so the Google sign-in consent screen has real URLs to link to -
 * Google shows "KAYA's privacy policy and terms of service" only if those
 * pages actually resolve. They are public (no auth), because the consent
 * screen is shown before anyone has signed in.
 *
 * The text is the same wording the app shows in its consent sheet. It is
 * extracted from the app's legal_documents.dart into resources/legal_content.json
 * so the two cannot say different things - regenerate that file if the app's
 * text changes.
 */
class LegalController extends Controller
{
    public function terms()
    {
        return $this->render('terms', 'Terms and Conditions');
    }

    public function privacy()
    {
        return $this->render('privacy', 'Privacy Policy');
    }

    /** How to delete a KAYA account. The public address Google Play asks for. */
    public function deleteAccount()
    {
        $email = config('mail.from.address');

        return response()->view('legal', [
            'which' => 'delete',
            'title' => 'Delete Your KAYA Account',
            'updated' => '10 December 2026',
            'sections' => [
                [
                    'title' => 'In the App',
                    'body' => "1. Open KAYA and sign in.\n2. Open Profile, then Settings.\n3. Tap Delete Account and follow the steps.\n\nYour account is deleted right away. You can also remove only your worker or employer profile there and keep the account.",
                ],
                [
                    'title' => 'Without the App',
                    'body' => "Send an email to {$email} from the email address on your account, with the subject \"Delete my account\". We will confirm it is you, delete the account and reply when it is done, within 30 days.",
                ],
                [
                    'title' => 'What Is Deleted',
                    'body' => 'Your name, email, phone, photos, bio, profiles, skills, work history, certificates, licenses, ID and business documents, consent records, saved jobs and notifications. Your open job posts are closed, your pending applications are withdrawn and your community posts end.',
                ],
                [
                    'title' => 'What Is Kept',
                    'body' => 'Records other people rely on, which no longer identify you: your Barya and top-up records, the reviews you gave, reports and bug reports, and the admin audit log. Messages you sent stay in the other person\'s chat under the name Deleted account. If the account was banned, scrambled copies of its email, phone number, Google account and phone code are kept so the ban cannot be avoided.',
                ],
                [
                    'title' => 'When It Cannot Be Deleted Yet',
                    'body' => 'While a hire is in progress, or while the account is suspended for a set time. Finish or cancel the hire, or wait for the suspension to end. Any Barya left is lost when the account is deleted.',
                ],
            ],
        ]);
    }

    private function render(string $which, string $title)
    {
        $data = json_decode(
            file_get_contents(resource_path('legal_content.json')),
            true,
        );

        return response()->view('legal', [
            'which' => $which,
            'title' => $title,
            'sections' => $data[$which] ?? [],
            'updated' => $data['updated'] ?? '',
        ]);
    }
}
