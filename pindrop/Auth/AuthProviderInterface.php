<?php

namespace Simp\Pindrop\Auth;

use Simp\Multiform\lib\form\Form;
use Simp\Multiform\lib\form\FormState;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

interface AuthProviderInterface
{
    public function id();

    public function label();

    public function form(Request $request, FormState $formState): Form|Response|RedirectResponse|array;

    public function customFormBuild(FormState $formState): ?callable;
}
