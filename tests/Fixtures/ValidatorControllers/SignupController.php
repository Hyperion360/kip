<?php

declare(strict_types=1);

namespace Kip\Tests\Fixtures\ValidatorControllers;

use Kip\Http\Request;
use Kip\Http\Response;
use Kip\Routing\Post;
use Kip\Validator;

/** The documented pattern: check, re-render with 422 on failure, save values() on success. */
final class SignupController
{
    public function __construct(private Request $request) {}

    #[Post]
    public function store(): Response
    {
        $form = Validator::check($this->request->post, [
            'name'  => ['required', 'max:40'],
            'email' => ['required', 'email'],
        ]);
        if (!$form->passed()) {
            $old = $form->old();
            $html = '<form><input name="name" value="' . htmlspecialchars($old['name'], ENT_QUOTES) . '">'
                . '<p>' . htmlspecialchars((string) $form->error('name'), ENT_QUOTES) . '</p>'
                . '<p>' . htmlspecialchars((string) $form->error('email'), ENT_QUOTES) . '</p></form>';
            return new Response($html, 422);
        }
        return Response::redirect('/signup/done?n=' . rawurlencode((string) $form->values()['name']));
    }
}
