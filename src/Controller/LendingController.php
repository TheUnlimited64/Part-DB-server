<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\User;
use App\Services\Lending\LendingCalendar;
use App\Services\Lending\LendingConflict;
use App\Services\Lending\LendingInventory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/lending')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LendingController extends AbstractController
{
    public function __construct(
        private readonly LendingInventory $inventory,
        private readonly LendingCalendar $calendar,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/catalogue', name: 'lending_catalogue', methods: ['GET'])]
    #[IsGranted('@lending.view_catalogue')]
    #[IsGranted('@parts.read')]
    public function catalogue(): Response
    {
        $showAvailability = $this->isGranted('@lending.view_availability');
        $canCheckout = $showAvailability && $this->isGranted('@lending.checkout');
        $actor = $this->actorId();
        $items = [];
        foreach ($this->inventory->catalogue() as $item) {
            $part = $this->em->getReference(Part::class, (int) $item['id']);
            if (!$part instanceof Part || !$this->isGranted('read', $part)) {
                continue;
            }

            $row = ['id' => $item['id'], 'name' => $item['name']];
            if ($showAvailability) {
                $availability = $this->inventory->availability($part, $actor);
                $row['status'] = $availability['status'];
                $row['checkout'] = $canCheckout && $availability['canCheckout'];
            }
            $items[] = $row;
        }

        return $this->privatePage('catalogue', [
            'items' => $items,
            'show_availability' => $showAvailability,
            'can_checkout' => $canCheckout,
        ]);
    }

    #[Route('', name: 'lending_open', methods: ['GET'])]
    #[IsGranted('@lending.view_availability')]
    #[IsGranted('@parts.read')]
    public function open(): Response
    {
        $showDates = $this->isGranted('@lending.view_due_dates');
        $showBorrowers = $this->isGranted('@lending.view_borrower');
        $loans = [];
        foreach ($this->inventory->openLoans($showDates, $showBorrowers) as $loan) {
            $part = $this->em->getReference(Part::class, (int) $loan['part_id']);
            if ($part instanceof Part && $this->isGranted('read', $part)) {
                $loan['overdue'] = false;
                if ($showDates) {
                    $loan['lent_date'] = $this->calendar->date($loan['lent_on']);
                    $loan['due_date'] = $this->calendar->date($loan['due_on']);
                    $loan['overdue'] = $loan['due_date'] < $this->calendar->today();
                }
                $loans[] = $loan;
            }
        }

        return $this->privatePage('open', [
            'loans' => $loans,
            'show_dates' => $showDates,
            'show_borrowers' => $showBorrowers,
            'can_return' => $this->isGranted('@lending.return'),
        ]);
    }

    #[Route('/checkout/{id<\d+>}', name: 'lending_checkout', methods: ['GET', 'POST'])]
    #[IsGranted('@lending.view_catalogue')]
    #[IsGranted('@lending.view_availability')]
    #[IsGranted('@lending.checkout')]
    #[IsGranted('read', 'part')]
    public function checkout(Part $part, Request $request): Response
    {
        $partId = $part->getID() ?? throw $this->createNotFoundException();
        $actor = $this->actorId();
        $today = $this->calendar->today()->format('Y-m-d');
        $dateOptions = [
            'widget' => 'single_text',
            'input' => 'string',
            'input_format' => 'Y-m-d',
            // Keep dates in the range shared by all supported database engines.
            'constraints' => [new Assert\NotBlank(), new Assert\Regex('/\A[1-9]\d{3}-\d{2}-\d{2}\z/')],
        ];
        $form = $this->createFormBuilder(['loan_id' => bin2hex(random_bytes(16)), 'lent_on' => $today], [
            'csrf_token_id' => 'lending_checkout_'.$partId,
        ])
            ->add('loan_id', HiddenType::class, [
                'constraints' => [new Assert\NotBlank(), new Assert\Regex('/\A[0-9a-f]{32}\z/')],
            ])
            ->add('borrower_name', TextType::class, [
                'label' => 'lending.borrower_name',
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 255)],
            ])
            ->add('borrower_email', EmailType::class, [
                'label' => 'lending.borrower_email',
                'constraints' => [new Assert\NotBlank(), new Assert\Email(mode: Assert\Email::VALIDATION_MODE_STRICT),
                    new Assert\Length(max: 254)],
            ])
            ->add('lent_on', DateType::class, $dateOptions + ['label' => 'lending.lent_on', 'attr' => ['max' => $today]])
            ->add('due_on', DateType::class, $dateOptions + ['label' => 'lending.due_on'])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{loan_id: string, borrower_name: string, borrower_email: string, lent_on: string, due_on: string} $data */
            $data = $form->getData();
            $validDates = true;
            if ($data['lent_on'] > $today) {
                $validDates = false;
                $form->get('lent_on')->addError(new FormError($this->translator->trans('lending.invalid_future')));
            }
            if ($data['due_on'] < $data['lent_on']) {
                $validDates = false;
                $form->get('due_on')->addError(new FormError($this->translator->trans('lending.invalid_due')));
            }
            if ($validDates) {
                try {
                    $this->inventory->checkout($partId, $actor, $data['loan_id'], $data['borrower_name'],
                        $data['borrower_email'], $data['lent_on'], $data['due_on']);
                    $this->addFlash('success', $this->translator->trans('lending.checked_out'));

                    return $this->redirectToRoute('lending_open', status: Response::HTTP_SEE_OTHER);
                } catch (LendingConflict) {
                    $this->addFlash('warning', $this->translator->trans('lending.conflict'));

                    return $this->redirectToRoute('lending_catalogue', status: Response::HTTP_SEE_OTHER);
                }
            }
        }

        if (!$form->isSubmitted()
            && (!in_array($part->getCategory()?->getID(), $this->inventory->enabledCategories(), true)
                || !$this->inventory->availability($part, $actor)['canCheckout'])) {
            return $this->privatePage('checkout', ['part_name' => $part->getName(), 'form' => null], Response::HTTP_CONFLICT);
        }

        return $this->privatePage('checkout', ['part_name' => $part->getName(), 'form' => $form->createView()],
            $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    #[Route('/return/{id<\d+>}/{loanId<[0-9a-f]{32}>}', name: 'lending_return', methods: ['POST'])]
    #[IsGranted('@lending.view_availability')]
    #[IsGranted('@lending.return')]
    #[IsGranted('read', 'part')]
    public function returnLoan(Part $part, string $loanId, Request $request): Response
    {
        $this->checkToken('lending_return_'.$loanId, $request);
        try {
            $this->inventory->returnLoan($loanId, $part->getID() ?? throw $this->createNotFoundException(), $this->actorId());
            $this->addFlash('success', $this->translator->trans('lending.returned'));
        } catch (LendingConflict) {
            $this->addFlash('warning', $this->translator->trans('lending.conflict'));
        }

        return $this->redirectToRoute('lending_open', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/categories', name: 'lending_categories', methods: ['GET'])]
    #[IsGranted('@lending.manage_categories')]
    #[IsGranted('@categories.edit')]
    public function categories(): Response
    {
        $categories = [];
        foreach ($this->em->getRepository(Category::class)->findAll() as $category) {
            if ($this->isGranted('edit', $category)) {
                $categories[] = ['id' => $category->getID(), 'path' => $category->getFullPath()];
            }
        }
        usort($categories, static fn (array $a, array $b): int => strnatcasecmp($a['path'], $b['path']));

        return $this->privatePage('categories', ['categories' => $categories, 'enabled' => $this->inventory->enabledCategories()]);
    }

    #[Route('/categories/{id<\d+>}', name: 'lending_category_update', methods: ['POST'])]
    #[IsGranted('@lending.manage_categories')]
    #[IsGranted('edit', 'category')]
    public function updateCategory(Category $category, Request $request): Response
    {
        $id = $category->getID() ?? throw $this->createNotFoundException();
        $this->checkToken('lending_category_'.$id, $request);
        try {
            $this->inventory->setCategory($id, $request->request->getBoolean('enable'));
        } catch (LendingConflict) {
            $this->addFlash('warning', $this->translator->trans('lending.conflict'));
        }

        return $this->redirectToRoute('lending_categories', status: Response::HTTP_SEE_OTHER);
    }

    private function actorId(): int
    {
        $user = $this->getUser();

        return ($user instanceof User ? $user->getID() : null) ?? throw $this->createAccessDeniedException();
    }

    private function checkToken(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }

    private function privatePage(string $template, array $context, int $status = Response::HTTP_OK): Response
    {
        return $this->render('lending/'.$template.'.html.twig', $context,
            new Response(status: $status, headers: ['Cache-Control' => 'private, no-store']));
    }
}
