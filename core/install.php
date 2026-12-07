<?php

use Simp\Core\Installer;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . "/mini_bootloader.inc";

$installer = new Installer;

$request = Request::createFromGlobals();

$form = $installer->multiStepInstallerForm($request);
$installationError = null;

$key = "installer_wizard";

// if ($request->isMethod(Request::METHOD_GET)) {
//     $form->clear($key);
// }

if ($request->isMethod(Request::METHOD_POST)) {
    $form->processSubmission($key, $request->request->all());
    if ($form->isComplete($key)) {
        $data = $form->getValues($key);
        $form->clear($key);
        $redirect = new RedirectResponse('/user/register');
        $redirect->send();
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Installer Wizard</title>
    <style>
        :root {
            color-scheme: light;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            color: #172033;
            background: #f3f5fa;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            margin: 0;
            padding: clamp(1rem, 5vw, 4rem) 1rem;
            display: grid;
            align-content: center;
            justify-items: center;
        }

        .installer-wizard {
            width: min(100%, 680px);
            padding: clamp(1.25rem, 5vw, 2.5rem);
            background: #fff;
            border: 1px solid #e1e6f0;
            border-radius: 20px;
            box-shadow: 0 20px 60px rgb(23 32 51 / 10%);
        }

        .multistep-form__title {
            margin: 0 0 .5rem;
            font-size: clamp(1.5rem, 4vw, 2rem);
            line-height: 1.2;
        }

        .multistep-form__progress {
            margin: 0 0 1.5rem;
            color: #667085;
            font-size: .9rem;
        }

        .multistep-form__step {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            gap: .55rem;
        }

        .multistep-form__step label {
            margin-top: .55rem;
            font-size: .92rem;
            font-weight: 650;
        }

        .multistep-form__step input,
        .multistep-form__step select,
        .multistep-form__step textarea {
            width: 100%;
            min-height: 2.9rem;
            padding: .7rem .85rem;
            border: 1px solid #cbd3e1;
            border-radius: 10px;
            background: #fff;
            color: inherit;
            font: inherit;
        }

        .multistep-form__step input:focus,
        .multistep-form__step select:focus,
        .multistep-form__step textarea:focus {
            outline: 3px solid rgb(79 70 229 / 18%);
            border-color: #4f46e5;
        }

        .multistep-form__navigation {
            display: flex;
            justify-content: space-between;
            gap: .75rem;
            margin-top: 1.5rem;
        }

        .multistep-form__button {
            min-height: 2.8rem;
            padding: .65rem 1.15rem;
            border: 0;
            border-radius: 10px;
            font: inherit;
            font-weight: 650;
            cursor: pointer;
        }

        .multistep-form__button--back {
            background: #edf0f6;
            color: #344054;
        }

        .multistep-form__button--next,
        .multistep-form__button--submit {
            margin-left: auto;
            background: #4f46e5;
            color: #fff;
        }

        .multistep-form__button:hover {
            filter: brightness(.95);
        }

        [role="alert"] {
            width: min(100%, 680px);
            margin: 0 0 1rem;
            padding: .85rem 1rem;
            border: 1px solid #f3b4b4;
            border-radius: 10px;
            background: #fff1f1;
            color: #9f2424;
        }

        @media (max-width: 480px) {
            body {
                align-content: start;
                padding: 1rem .75rem;
            }

            .installer-wizard {
                border-radius: 14px;
            }

            .multistep-form__navigation {
                flex-wrap: wrap;
            }
        }
    </style>
</head>

<body>
    <?php if ($installationError !== null): ?>
        <p role="alert"><?= htmlspecialchars($installationError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
    <?php endif; ?>
    <?= $form->render($key, $form->getCurrentStep($key)); ?>
</body>

</html>