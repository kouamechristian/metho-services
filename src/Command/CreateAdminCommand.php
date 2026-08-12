<?php

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Crée un compte administrateur du back office.
 *
 * Utilisable en mode interactif (les valeurs manquantes sont demandées) ou
 * entièrement en ligne de commande, par exemple lors d'un déploiement :
 *
 *   php bin/console app:create-admin --email=... --nom=... --prenom=... --password=... --no-interaction
 */
#[AsCommand(
    name: 'app:create-admin',
    description: 'Crée un compte administrateur pour le back office',
)]
class CreateAdminCommand extends Command
{
    private const MIN_PASSWORD_LENGTH = 8;

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly ValidatorInterface $validator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Adresse e-mail (identifiant de connexion)')
            ->addOption('nom', null, InputOption::VALUE_REQUIRED, 'Nom de famille')
            ->addOption('prenom', null, InputOption::VALUE_REQUIRED, 'Prénom')
            ->addOption('telephone', null, InputOption::VALUE_REQUIRED, 'Numéro de téléphone (facultatif)')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Mot de passe en clair (sera hashé)')
        ;
    }

    protected function interact(InputInterface $input, OutputInterface $output): void
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Création d\'un compte administrateur');

        if (!$input->getOption('email')) {
            $input->setOption('email', $io->ask('Adresse e-mail', null, $this->emailValidator(...)));
        }

        if (!$input->getOption('prenom')) {
            $input->setOption('prenom', $io->ask('Prénom', null, $this->requiredValidator(...)));
        }

        if (!$input->getOption('nom')) {
            $input->setOption('nom', $io->ask('Nom', null, $this->requiredValidator(...)));
        }

        if (!$input->getOption('telephone')) {
            $input->setOption('telephone', $io->ask('Téléphone (facultatif)'));
        }

        if (!$input->getOption('password')) {
            $password = $io->askHidden('Mot de passe', $this->passwordValidator(...));
            $confirmation = $io->askHidden('Confirmez le mot de passe');

            if ($password !== $confirmation) {
                throw new \RuntimeException('Les deux mots de passe saisis ne correspondent pas.');
            }

            $input->setOption('password', $password);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $email = $input->getOption('email');
        $nom = $input->getOption('nom');
        $prenom = $input->getOption('prenom');
        $password = $input->getOption('password');
        $telephone = $input->getOption('telephone');

        foreach (['email' => $email, 'nom' => $nom, 'prenom' => $prenom, 'password' => $password] as $name => $value) {
            if (!$value) {
                $io->error(sprintf('L\'option --%s est obligatoire en mode non interactif.', $name));

                return Command::INVALID;
            }
        }

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $io->error(sprintf('Le mot de passe doit contenir au moins %d caractères.', self::MIN_PASSWORD_LENGTH));

            return Command::INVALID;
        }

        if (null !== $this->userRepository->findOneByEmail($email)) {
            $io->error(sprintf('Un compte existe déjà avec l\'adresse « %s ».', $email));

            return Command::FAILURE;
        }

        $user = (new User())
            ->setEmail($email)
            ->setNom($nom)
            ->setPrenom($prenom)
            ->setTelephone($telephone ?: null)
            ->setActif(true)
            ->setRoles([User::ROLE_ADMIN])
        ;
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));

        $violations = $this->validator->validate($user);
        if (count($violations) > 0) {
            $io->error('Les données saisies sont invalides :');
            foreach ($violations as $violation) {
                $io->writeln(sprintf(' • %s : %s', $violation->getPropertyPath(), $violation->getMessage()));
            }

            return Command::INVALID;
        }

        $this->userRepository->save($user);

        $io->success(sprintf('Compte administrateur créé : %s (%s).', $user->getNomComplet(), $user->getEmail()));
        $io->writeln('Connexion : /connexion');

        return Command::SUCCESS;
    }

    private function requiredValidator(?string $value): string
    {
        if (null === $value || '' === trim($value)) {
            throw new \RuntimeException('Cette valeur est obligatoire.');
        }

        return trim($value);
    }

    private function emailValidator(?string $value): string
    {
        $email = $this->requiredValidator($value);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('Cette adresse e-mail n\'est pas valide.');
        }

        if (null !== $this->userRepository->findOneByEmail($email)) {
            throw new \RuntimeException(sprintf('Un compte existe déjà avec l\'adresse « %s ».', $email));
        }

        return $email;
    }

    private function passwordValidator(?string $value): string
    {
        if (null === $value || mb_strlen($value) < self::MIN_PASSWORD_LENGTH) {
            throw new \RuntimeException(sprintf('Le mot de passe doit contenir au moins %d caractères.', self::MIN_PASSWORD_LENGTH));
        }

        return $value;
    }
}
