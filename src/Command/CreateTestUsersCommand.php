<?php

namespace App\Command;

use App\Entity\CustomerRequest;
use App\Entity\ExternalUserData;
use App\Entity\User;
use App\Entity\UserCustomer;
use App\Entity\UserRole;
use App\Enum\CustomerRequestStatus;
use App\Enum\CustomerRequestType;
use App\Repository\RoleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:create-test-users',
    description: 'Crea usuarios de prueba para cada rol del sistema',
)]
class CreateTestUsersCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $hasher,
        private RoleRepository $roleRepo,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $passwords = [];

        $usuarios = [
            // email                                 firstName    lastName     cuit          roleName              internal  cliente     razonSocial
            ['test.comprador@racklatina.com.ar',      'Comprador','Test',      99000003,  'ROLE_COMPRADOR',     false, '01000225', 'YPF S.A.'],
            ['test.admin-ext@racklatina.com.ar',      'Administ', 'Test',      99000004,  'ROLE_ADMINISTRACION',false, '01000225', 'YPF S.A.'],
            ['test.ingeniero1@racklatina.com.ar',     'Ingeniero','N1 Test',   99000005,  'ROLE_INGENIERO_N1',  false, '01000225', 'YPF S.A.'],
            ['test.ingeniero2@racklatina.com.ar',     'Ingeniero','N2 Test',   99000006,  'ROLE_INGENIERO_N2',  false, '01000225', 'YPF S.A.'],
            // Cliente de Uruguay real (dbschemaid UY) — para probar el catálogo UY (Advisor_Stock_Uy).
            ['test.comprador.uy@racklatina.com.ar',   'Comprador','UY Test',   99000007,  'ROLE_COMPRADOR',     false, '02000092', 'LANAS TRINIDAD S.A.'],
        ];

        $creados = 0;
        $omitidos = 0;

        foreach ($usuarios as [$email, $firstName, $lastName, $cuit, $roleName, $isInternal, $clienteCodigo, $razonSocial]) {
            $roleSlug = ucfirst(strtolower(str_replace(['ROLE_', '_'], ['', ''], $roleName)));
            $password = $roleSlug . '123!';
            $passwords[$email] = $password;

            $existente = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
            if ($existente) {
                $existente->setPassword($this->hasher->hashPassword($existente, $password));
                $this->em->persist($existente);
                $io->writeln("  <info>PSW</info>  {$email} → password actualizada");

                if (!$isInternal) {
                    $yaAsociado = $this->em->getRepository(UserCustomer::class)->findOneBy([
                        'user' => $existente,
                        'cliente' => $clienteCodigo,
                    ]);
                    if (!$yaAsociado) {
                        $customerRequest = new CustomerRequest();
                        $customerRequest->setRequestType(CustomerRequestType::REPRESENTACION);
                        $customerRequest->setStatus(CustomerRequestStatus::APROBADO);
                        $customerRequest->setUserRequest($existente);
                        $customerRequest->setData(['cliente' => $clienteCodigo, 'razon_social' => $razonSocial]);
                        $this->em->persist($customerRequest);

                        $userCustomer = new UserCustomer();
                        $userCustomer->setUser($existente);
                        $userCustomer->setCliente($clienteCodigo);
                        $userCustomer->setCustomerRequest($customerRequest);
                        $this->em->persist($userCustomer);

                        $io->writeln("  <info>EMPRESA</info> {$email} → {$razonSocial} ({$clienteCodigo})");
                        $creados++;
                    } else {
                        $io->writeln("  <comment>SKIP</comment> {$email} (ya tiene empresa asociada)");
                        $omitidos++;
                    }
                } else {
                    $io->writeln("  <comment>SKIP</comment> {$email} (ya existe)");
                    $omitidos++;
                }
                continue;
            }

            $role = $this->roleRepo->findOneBy(['name' => $roleName]);
            if (!$role) {
                $io->writeln("  <error>ERROR</error> Rol {$roleName} no encontrado en DB");
                continue;
            }

            $user = new User();
            $user->setEmail($email);
            $user->setFirstName($firstName);
            $user->setLastName($lastName);
            $user->setNationalIdNumber($cuit);
            $user->setPassword($this->hasher->hashPassword($user, $password));

            if (!$isInternal) {
                $ext = new ExternalUserData();
                $ext->setUser($user);
                $ext->setPhoneNumber('1100000000');
                $ext->setJobTitle('Test');
                $ext->setCompanyName('Empresa Test');
                $ext->setVerified(true);
                $ext->setProfileCompleted(true);
                $this->em->persist($ext);

                $customerRequest = new CustomerRequest();
                $customerRequest->setRequestType(CustomerRequestType::REPRESENTACION);
                $customerRequest->setStatus(CustomerRequestStatus::APROBADO);
                $customerRequest->setUserRequest($user);
                $customerRequest->setData(['cliente' => $clienteCodigo, 'razon_social' => $razonSocial]);
                $this->em->persist($customerRequest);

                $userCustomer = new UserCustomer();
                $userCustomer->setUser($user);
                $userCustomer->setCliente($clienteCodigo);
                $userCustomer->setCustomerRequest($customerRequest);
                $this->em->persist($userCustomer);
            }

            $userRole = new UserRole();
            $userRole->setUser($user);
            $userRole->setRole($role);

            $this->em->persist($user);
            $this->em->persist($userRole);
            $creados++;

            $io->writeln("  <info>OK</info>  {$email} → {$roleName}");
        }

        $this->em->flush();

        $io->newLine();
        $io->success("Creados: {$creados} | Omitidos: {$omitidos}");
        if ($passwords) {
            $io->writeln('Passwords generadas:');
            foreach ($passwords as $email => $pass) {
                $io->writeln("  {$email} → <comment>{$pass}</comment>");
            }
        }

        return Command::SUCCESS;
    }
}
