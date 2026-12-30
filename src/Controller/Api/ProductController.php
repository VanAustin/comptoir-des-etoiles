<?php

namespace App\Controller\Api;

use App\Entity\Device;
use App\Entity\Product;
use App\Entity\ProductComponent;
use App\Enum\DeviceRole;
use App\Menu\Categories;
use App\Repository\ProductRepository;
use App\Service\AuditLogger;
use App\Service\Revisions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Bouton « Épuisé » de la passe et des caisses. Une décision des bénévoles, indépendante du stock
 * calculé, qui reste une information.
 */
class ProductController extends AbstractController
{
    /** Articles que la passe peut marquer : tous ceux du menu, sauf les formules (déduites). */
    #[IsGranted('ROLE_KITCHEN')]
    #[Route('/api/products', name: 'api_products', methods: ['GET'])]
    public function list(#[CurrentUser] Device $device, ProductRepository $products): JsonResponse
    {
        $event = $device->getEvent();

        return new JsonResponse(['products' => array_map(static fn (Product $p): array => [
            'id' => $p->getId(),
            'name' => $p->getName(),
            'category' => $p->getCategory(),
            'soldOut' => $p->isSoldOut(),
        ], array_values(array_filter(Categories::sort($event, $products->findForEvent($event)), static fn (Product $p): bool => !$p->isFormula())))]);
    }

    /**
     * Corps : {"soldOut": true} ou {"soldOut": false}. L'état voulu, pas une bascule : renvoyée, ou
     * envoyée par deux tablettes, la demande ne change rien de plus.
     * Réponse : tous les articles épuisés de l'événement, formules comprises.
     */
    #[Route('/api/products/{id}/sold-out', name: 'api_products_sold_out', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function soldOut(#[CurrentUser] Device $device, int $id, Request $request, ProductRepository $products, Revisions $revisions, AuditLogger $auditLogger): JsonResponse
    {
        if (!$this->isGranted(DeviceRole::Kitchen->securityRole()) && !$this->isGranted(DeviceRole::Till->securityRole())) {
            throw $this->createAccessDeniedException();
        }

        try {
            $soldOut = $request->toArray()['soldOut'] ?? null;
        } catch (\Throwable) {
            $soldOut = null;
        }
        if (!\is_bool($soldOut)) {
            return new JsonResponse(['error' => 'Demande illisible : indiquez si l\'article est épuisé ou non.'], Response::HTTP_BAD_REQUEST);
        }

        $event = $device->getEvent();
        $product = $products->findOneInEvent($event, $id);
        $menu = $products->findForEvent($event);
        if (null === $product || (DeviceRole::Till === $device->getRole() && !self::concernsTill($device, $product, $menu))) {
            return new JsonResponse(['error' => 'Cet article n\'est pas au menu de cette tablette.'], Response::HTTP_NOT_FOUND);
        }
        if ($product->isFormula()) {
            return new JsonResponse(['error' => 'Une formule suit ses articles : marquez celui qui manque.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($product->isSoldOut() !== $soldOut) {
            $before = $product->getSoldOutAt();
            $product->setSoldOut($soldOut);
            $auditLogger->log(
                $soldOut ? 'product.sold_out' : 'product.back_on_sale',
                'product:'.$product->getId().' '.$product->getName(),
                before: null === $before ? null : ['soldOutAt' => $before->format(\DATE_ATOM)],
                actor: $device,
            );
            $revisions->flushMenu($event);
        }

        return new JsonResponse(['soldOutIds' => array_values(array_map(
            static fn (Product $p): ?int => $p->getId(),
            array_filter($menu, static fn (Product $p): bool => $p->isSoldOut()),
        ))]);
    }

    /**
     * Une caisse ne marque que ce qu'elle vend, et les articles de ses formules
     * (même règle dans public/js/sold-out-rules.js).
     *
     * @param list<Product> $menu
     */
    private static function concernsTill(Device $device, Product $product, array $menu): bool
    {
        if ($product->isSoldAlone() && $device->sells($product)) {
            return true;
        }
        foreach ($menu as $formula) {
            if ($device->sells($formula) && $formula->getComponents()->exists(static fn (int $key, ProductComponent $c): bool => $c->getComponent() === $product)) {
                return true;
            }
        }

        return false;
    }
}
