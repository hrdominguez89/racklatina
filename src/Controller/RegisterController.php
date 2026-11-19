<?php

namespace App\Controller;

use App\Entity\CustomerRequest;
use App\Entity\ExternalUserData;
use App\Entity\User;
use App\Entity\UserRole;
use App\Enum\CustomerRequestStatus;
use App\Enum\CustomerRequestType;
use App\Form\RegistrationFormType;
use App\Repository\ClientesRepository;
use App\Repository\RoleRepository;
use App\Services\PasswordPolicyService;
use App\Services\RecaptchaService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class RegisterController extends AbstractController
{
    public function __construct(
        private MailerInterface $mailer,
        private ClientesRepository $clienteRepository,
        private RecaptchaService $recaptcha,
        private PasswordPolicyService $passwordPolicy,
    ) {
        $this->mailer = $mailer;
        $this->clienteRepository = $clienteRepository;
    }
    #[Route('/registro', name: 'app_register')]
    public function index(
        Request $request,
        EntityManagerInterface $em,
        RoleRepository $roleRepository,
        MailerInterface $mailer
    ): Response {
        $user = new User();
        $form = $this->createForm(RegistrationFormType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $recaptchaToken = $request->request->get('g-recaptcha-response');
            if (!$this->recaptcha->verificar($recaptchaToken, $request->getClientIp())) {
                return $this->render('register/register.html.twig', [
                    'form' => $form->createView(),
                    'recaptcha_error' => 'Por favor, confirmá que no sos un robot.',
                ]);
            }

            $usuarioExistente = $em->getRepository(User::class)->findOneBy(['email' => $user->getEmail()]);
            if ($usuarioExistente !== null) {
                // Mismo mensaje y redirect que un alta real exitosa: ni el texto ni el campo
                // deben delatar si el email ya estaba registrado (ticket 10).
                // Avisamos al DUEÑO real de la cuenta (no a quien completó el form) de que
                // alguien intentó registrarse con su correo, con un link para recuperar la
                // contraseña por si fue él mismo que no se acordaba de que ya tenía cuenta.
                $avisoExistente = (new Email())
                    ->from($_ENV['MAIL_FROM'])
                    ->to($usuarioExistente->getEmail())
                    ->subject('Intentaron registrarse con tu correo en Racklatina')
                    ->html($this->renderView('emails/intento_registro_existente.html.twig', [
                        'user' => $usuarioExistente,
                        'forgotPasswordUrl' => $this->generateUrl('app_forgot_password', [], UrlGeneratorInterface::ABSOLUTE_URL),
                    ]));
                $mailer->send($avisoExistente);

                $this->addFlash('success', 'Se le envió un email a su cuenta para confirmar el registro.');
                return $this->redirectToRoute('app_login');
            }

            $this->passwordPolicy->aplicarCambio($user, $form->get('plainPassword')->getData());

            $external = new ExternalUserData();
            $cuit = $form->get('cuit')->getData();
            $companyName = $form->get('companyName')->getData();
            if (!$companyName && $cuit) {
                $cliente = $this->clienteRepository->findOneBy(['cuit' => $cuit]);
                $companyName = $cliente?->getRazonSocial() ?? '';
            }
            $external->setCompanyName($companyName ?? '');
            $external->setPhoneNumber($form->get('phoneNumber')->getData());
            $external->setJobTitle($form->get('jobTitle')->getData());
            $external->setDomicilio($form->get('domicilio')->getData());
            $external->setCodigoPostal($form->get('codigoPostal')->getData());
            $external->setLocalidad($form->get('localidad')->getData());
            $external->setProvincia($form->get('provincia')->getData());
            $external->setTipoCliente($form->get('tipoCliente')->getData());
            $external->setSegmento($form->get('segmento')->getData());
            $external->setUser($user);
            $user->setExternalUserData($external);

            // Asignar rol seleccionado
            $roleId = $form->get('role')->getData();
            if ($roleId) {
                $role = $roleRepository->find($roleId);
                if ($role) {
                    $userRole = new UserRole();
                    $userRole->setRole($role);
                    $userRole->setUser($user);
                    $user->addUserRole($userRole);
                    $em->persist($userRole);
                }
            }

            // ✅ Generar token UUID y vencimiento a 48 horas
            $user->setAccountToken(Uuid::v4()->toRfc4122());
            $user->setAccountTokenExpiresAt(new \DateTimeImmutable('+48 hours'));

            $em->persist($user);
            $em->persist($external);
            try
            {
                $em->flush();
                $confirmationUrl = $this->generateUrl(
                'app_confirm_account',
                ['token' => $user->getAccountToken()],
                UrlGeneratorInterface::ABSOLUTE_URL
                );
                $email = (new Email())
                    ->from($_ENV['MAIL_FROM'])
                    ->to($user->getEmail())
                    ->subject('Confirmación de cuenta - Racklatina')
                    ->html($this->renderView('emails/confirm_account.html.twig', [
                        'user' => $user,
                        'confirmationUrl' => $confirmationUrl
                    ]));

                $mailer->send($email);
                
                $formData = $request->request->all();
                $cuit     = $formData["registration_form"]["cuit"] ?? null;
                $cliente  = $cuit ? $this->clienteRepository->findOneBy(['cuit' => $cuit]) : null;

                if ($cliente) {
                    // Cliente existente en Calypso: crear solicitud de representación
                    $data[] = [
                        'cuit'       => $cuit,
                        'id'         => $cliente->getCodigoCalipso(),
                        'razonSocial'=> $cliente->getRazonSocial(),
                    ];
                    $solicitud = $this->generarSolicitudDeRepresentacion($user, $em, $data);
                    $this->enviarMailDeSolicitudDeRepresentacion($user, (object)$data, $solicitud->getId());
                } else {
                    // No-cliente: notificar a Racklatina para revisión manual
                    $this->enviarMailNuevoNoCliente($user);
                }

                $this->addFlash('success', 'Se le envió un email a su cuenta para confirmar el registro.');
                return $this->redirectToRoute('app_login');
            }
            catch(UniqueConstraintViolationException $ex)
            {
                $this->addFlash('danger', 'El DNI ingresado ya se encuentra registrado.');
                return $this->redirectToRoute('app_register');
            }
            catch(Exception $ex)
            {
                $this->addFlash('danger', 'Error: '.$ex->getMessage());
                return $this->redirectToRoute('app_register');
            }
        }
        return $this->render('register/register.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/registro/confirmar/{token}', name: 'app_confirm_account')]
    public function confirmAccount(string $token, EntityManagerInterface $em, MailerInterface $mailer): Response
    {
        $user = $em->getRepository(User::class)->findOneBy(['accountToken' => $token]);

        if (!$user || $user->getAccountTokenExpiresAt() < new \DateTimeImmutable()) {
            //hacer mensaje de error.
            $this->addFlash('danger', 'El enlace de confirmación ha expirado o es inválido.');
            return $this->redirectToRoute('app_login');
        }

        $user->getExternalUserData()->setVerified(true);
        $user->setAccountToken(null);
        $user->setAccountTokenExpiresAt(null);
        $em->flush();

        $email = (new Email())
            ->from($_ENV['MAIL_FROM'])
            ->to($user->getEmail())
            ->subject('¡Cuenta verificada correctamente!')
            ->html($this->renderView('emails/account_verified.html.twig', [
                'user' => $user,
            ]));

        $mailer->send($email);

        $this->addFlash('success', 'Cuenta validada con éxito. Ya podés iniciar sesión.');
        return $this->redirectToRoute('app_login');
    }

    #[Route('/registro/reenviar-confirmacion', name: 'app_resend_confirmation', methods: ['GET', 'POST'])]
    public function resendConfirmation(
        Request $request,
        EntityManagerInterface $em,
        MailerInterface $mailer
    ): Response {
        if ($request->isMethod('POST')) {
            $email = $request->request->get('email');

            if (!$email) {
                $this->addFlash('danger', 'Debés ingresar un E-Mail válido.');
                return $this->redirectToRoute('app_resend_confirmation');
            }

            $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);

            if (!$user || $user->isInternal()) {
                // No revelar existencia del usuario
                $this->addFlash('success', 'Su cuenta no se encuentra en nuestros registros.');
                return $this->redirectToRoute('app_login');
            }

            $external = $user->getExternalUserData();

            if ($external->isVerified()) {
                $this->addFlash('info', 'Tu cuenta ya está verificada. Podés iniciar sesión.');
                return $this->redirectToRoute('app_login');
            }

            // Regenerar token y expiración
            $user->setAccountToken(Uuid::v4()->toRfc4122());
            $user->setAccountTokenExpiresAt(new \DateTimeImmutable('+48 hours'));
            $em->flush();

            $confirmationUrl = $this->generateUrl(
                'app_confirm_account',
                ['token' => $user->getAccountToken()],
                UrlGeneratorInterface::ABSOLUTE_URL
            );

            $email = (new Email())
                ->from($_ENV['MAIL_FROM'])
                ->to($user->getEmail())
                ->subject('Confirmación de cuenta - Racklatina')
                ->html($this->renderView('emails/confirm_account.html.twig', [
                    'user' => $user,
                    'confirmationUrl' => $confirmationUrl
                ]));

            $mailer->send($email);

            $this->addFlash('success', 'Se te envió un nuevo correo de confirmación.');
            return $this->redirectToRoute('app_login');
        }

        // Renderizar formulario
        return $this->render('register/resend_token_validation.html.twig');
    }

    public function generarSolicitudDeRepresentacion($user,$em,$clientes)
    {
        $solicitud = new CustomerRequest();
        $solicitud->setRequestType(CustomerRequestType::REPRESENTACION);
        $solicitud->setStatus(CustomerRequestStatus::PENDIENTE);
        $solicitud->setUserRequest($user);
        $solicitud->setData($clientes);

        $em->persist($solicitud);
        $em->flush();
        return $solicitud;
    }
    public function enviarMailDeSolicitudDeRepresentacion($representante,$representados,$solicitud_id)
    {
         $template = "emails/solicitud_de_representacion.html.twig";
        $email = (new Email())
            ->from($_ENV['MAIL_FROM'])
            ->to($_ENV['MAIL_CENTRO_RAC'])
            ->subject('Solicitud de Representación')
            ->html($this->renderView($template, [
                'solicitud_id' => $solicitud_id,
                'representante' => $representante,
                'representados' => $representados
            ]));
        $this->mailer->send($email);
    }

    private function enviarMailNuevoNoCliente(User $user): void
    {
        $external = $user->getExternalUserData();
        $email = (new Email())
            ->from($_ENV['MAIL_FROM'])
            ->to($_ENV['MAIL_CENTRO_RAC'])
            ->subject('Nuevo registro – usuario sin cuenta Calypso')
            ->html($this->renderView('emails/registro_no_cliente.html.twig', [
                'user'     => $user,
                'external' => $external,
            ]));
        $this->mailer->send($email);
    }

    #[Route('/registro/obtener', name: 'reg_cliente_cuit', methods: ['POST'])]
public function obtenerSRLcuit(Request $request): JsonResponse
{
    $data = json_decode($request->getContent(), true);
    $cuit = $data["cuit"] ?? null;
    
    if (!$cuit) {
        return $this->json(['success' => false, 'message' => 'CUIT requerido']);
    }
    
    $cliente = $this->clienteRepository->findOneBy(["cuit" => $cuit]);
    
    if (!$cliente) {
        return $this->json(['success' => false, 'message' => 'Cliente no encontrado']);
    }
    
    return $this->json([
        'success' => true, 
        'companyName' => $cliente->getRazonSocial()
    ]);
}
}