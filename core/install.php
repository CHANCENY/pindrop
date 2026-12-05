<?php

use Simp\Core\Installer;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__. "/mini_bootloader.inc";

$installer = new Installer;

$request = Request::createFromGlobals();

$form = $installer->multiStepInstallerForm($request);

$key = "installer_wizard";

// if ($request->isMethod(Request::METHOD_GET)) {
//     $form->clear($key);
// }

if ($request->isMethod(Request::METHOD_POST)) {
    $form->processSubmission($key, $request->request->all());
    if ($form->isComplete($key)) {
        $data = $form->getValues($key);
        if ($installer->processWizard($data)) {
            $form->clear($key);
            $redirect = new RedirectResponse('/user/register');
            $redirect->send();
        }
        
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Installer Wizard</title>
</head>
<body>
    <?= $form->render($key, $form->getCurrentStep($key)); ?>
</body>
</html>