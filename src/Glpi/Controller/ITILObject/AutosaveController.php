<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace Glpi\Controller\ITILObject;

use CommonITILObject;
use Glpi\Controller\AbstractController;
use Glpi\Event;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Ticket;

use function Safe\json_decode;

/**
 * Save the fields of the side panel of an ITIL object (ticket, change, problem)
 * as soon as they are modified.
 *
 * Only the modified fields are submitted, so concurrent modifications of other
 * fields are not overwritten.
 */
final class AutosaveController extends AbstractController
{
    /**
     * Fields whose modification changes the structure of the page
     * (available actions, service levels, ...).
     */
    private const RELOAD_FIELDS = [
        'entities_id',
        'status',
        'slas_id_tto',
        'slas_id_ttr',
    ];

    /**
     * Bookkeeping fields, that are not displayed in the side panel.
     */
    private const IGNORED_FIELDS = [
        'date_mod',
        'users_id_lastupdater',
        'takeintoaccountdate',
        'begin_waiting_date',
        'waiting_duration',
        'sla_waiting_duration',
        'ola_waiting_duration',
    ];

    #[Route(
        '/ITILObject/{itemtype}/{id}/Autosave',
        name: 'glpi_itilobject_autosave',
        methods: ['POST'],
        requirements: [
            'itemtype' => 'Ticket|Change|Problem',
            'id'       => '\d+',
        ],
    )]
    public function __invoke(string $itemtype, int $id, Request $request): JsonResponse
    {
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof CommonITILObject) {
            throw new BadRequestHttpException();
        }
        if (!$item->getFromDB($id)) {
            throw new NotFoundHttpException();
        }

        // Same rights checks as the `update` action of the `front/*.form.php` files
        $can_update = $item instanceof Ticket
            // The global right is not enough, the ticket must also be accessible
            ? $item::canUpdate() && $item->can($id, READ)
            : $item->can($id, UPDATE);
        if (!$can_update) {
            throw new AccessDeniedHttpException();
        }

        $submitted = $this->getInput($request);
        $input = $item->enforceReadonlyFields($submitted);
        $input['id'] = $id;

        $fields_before   = $item->fields;
        $template_before = $this->getTemplateId($item);

        $success = $item->update($input);
        if ($success) {
            Event::log(
                $id,
                strtolower($item::class),
                4,
                $item instanceof Ticket ? 'tracking' : 'maintain',
                //TRANS: %s is the user login
                sprintf(__('%s updates an item'), $_SESSION["glpiname"])
            );
        }

        // Some fields may be modified after the main update (e.g. status changed when a technician is assigned)
        $item->getFromDB($id);

        // The user may have lost the right to see the item (e.g. after being unassigned)
        if (!$item->can($id, READ)) {
            Session::addMessageAfterRedirect(
                __s('You have been redirected because you no longer have access to this ticket'),
                true,
                ERROR
            );
            return new JsonResponse([
                'success'  => $success,
                'redirect' => $item::getSearchURL(),
            ]);
        }

        $reload = $success && (
            $template_before !== $this->getTemplateId($item)
            // Compare with the submitted values, as the readonly fields are removed from the input
            || $this->hasStructuralChanges($item, $fields_before, $submitted)
        );

        return new JsonResponse(
            [
                'success'  => $success,
                // Session messages will be displayed after the page reload
                'reload'   => $reload,
                'messages' => $reload ? [] : $this->consumeSessionMessages(),
            ],
            $success ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY
        );
    }

    /**
     * Get the update input from the request, with the same pre-processing as
     * in the `front/*.form.php` files.
     *
     * @return array<string, mixed>
     */
    private function getInput(Request $request): array
    {
        $input = $request->request->all();
        unset($input['id'], $input['update'], $input['_update']);

        // `_actors` virtual field stores JSON
        if (isset($input['_actors']) && is_string($input['_actors'])) {
            $input['_actors'] = $input['_actors'] !== '' ? json_decode($input['_actors'], true) : [];
        }

        return $input;
    }

    /**
     * Get the ID of the template used to display the item form.
     */
    private function getTemplateId(CommonITILObject $item): int
    {
        $template_class = $item::getTemplateClass();
        $template_fkey  = $template_class::getForeignKeyField();

        $template = $item->getITILTemplateToUse(
            $item->fields[$template_fkey] ?? 0,
            $item instanceof Ticket ? $item->fields['type'] : null,
            $item->fields['itilcategories_id'],
            $item->fields['entities_id']
        );

        return (int) ($template->fields['id'] ?? 0);
    }

    /**
     * Whether the page must be reloaded to reflect the changes made on the server side.
     *
     * @param array<string, mixed> $fields_before
     * @param array<string, mixed> $input
     */
    private function hasStructuralChanges(CommonITILObject $item, array $fields_before, array $input): bool
    {
        // Linked ITIL objects and OLAs lists are not refreshed without a page reload
        if ((int) ($input['_link']['items_id_2'] ?? 0) > 0 || array_key_exists('_olas_id', $input)) {
            return true;
        }

        foreach ($item->fields as $field => $value) {
            if (in_array($field, self::IGNORED_FIELDS, true) || str_ends_with($field, '_delay_stat')) {
                continue;
            }

            $is_modified = ($fields_before[$field] ?? null) != $value;
            if ($is_modified && in_array($field, self::RELOAD_FIELDS, true)) {
                return true;
            }

            if (array_key_exists($field, $input)) {
                // The stored value differs from the submitted one (readonly field, computed by rules, ...)
                if (!is_array($input[$field]) && !$this->isSameValue((string) $input[$field], (string) $value)) {
                    return true;
                }
            } elseif ($is_modified) {
                // The field has been modified as a side effect of the update
                return true;
            }
        }

        return false;
    }

    private function isSameValue(string $submitted, string $stored): bool
    {
        // Dates may be submitted without seconds
        return $submitted === $stored || $submitted . ':00' === $stored;
    }

    /**
     * @return array{info: string[], warning: string[], error: string[]}
     */
    private function consumeSessionMessages(): array
    {
        $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];

        return [
            'info'    => array_values($messages[INFO] ?? []),
            'warning' => array_values($messages[WARNING] ?? []),
            'error'   => array_values($messages[ERROR] ?? []),
        ];
    }
}
