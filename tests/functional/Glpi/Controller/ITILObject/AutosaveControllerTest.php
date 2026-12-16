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

namespace tests\units\Glpi\Controller\ITILObject;

use Change;
use CommonITILActor;
use Glpi\Controller\ITILObject\AutosaveController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Tests\DbTestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Ticket;
use Ticket_User;
use User;

use function Safe\json_decode;
use function Safe\json_encode;

final class AutosaveControllerTest extends DbTestCase
{
    public function testOnlySubmittedFieldsAreUpdated(): void
    {
        $this->login();
        $ticket = $this->createTicket();

        // Concurrent modification, that must not be overwritten
        $this->updateItem(Ticket::class, $ticket->getID(), ['externalid' => 'EXT-1']);

        $response = $this->callController(Ticket::class, $ticket->getID(), [
            'urgency'  => 4,
            'priority' => 4,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $data = $this->getData($response);
        $this->assertTrue($data['success']);
        $this->assertFalse($data['reload']);
        // The "Item successfully updated" message is not displayed on each modification
        $this->assertSame(['info' => [], 'warning' => [], 'error' => []], $data['messages']);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertSame(4, $ticket->fields['urgency']);
        $this->assertSame(4, $ticket->fields['priority']);
        $this->assertSame('EXT-1', $ticket->fields['externalid']);
    }

    public function testStatusChangeRequiresReload(): void
    {
        $this->login();
        $ticket = $this->createTicket();

        $response = $this->callController(Ticket::class, $ticket->getID(), [
            'status' => Ticket::WAITING,
        ]);

        $data = $this->getData($response);
        $this->assertTrue($data['success']);
        $this->assertTrue($data['reload']);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertSame(Ticket::WAITING, $ticket->fields['status']);
    }

    public function testActorsAreDecoded(): void
    {
        $this->login();
        $ticket = $this->createTicket();
        $tech_id = getItemByTypeName(User::class, 'tech', true);

        $response = $this->callController(Ticket::class, $ticket->getID(), [
            '_actors' => json_encode([
                'requester' => [],
                'observer'  => [
                    [
                        'itemtype'          => User::class,
                        'items_id'          => $tech_id,
                        'use_notification'  => 1,
                        'alternative_email' => '',
                    ],
                ],
                'assign'    => [],
            ]),
        ]);

        $data = $this->getData($response);
        $this->assertTrue($data['success']);

        $this->assertTrue((new Ticket_User())->getFromDBByCrit([
            'tickets_id' => $ticket->getID(),
            'users_id'   => $tech_id,
            'type'       => CommonITILActor::OBSERVER,
        ]));
    }

    public function testChangeIsUpdated(): void
    {
        $this->login();
        $change = $this->createItem(Change::class, [
            'name'        => __FUNCTION__,
            'content'     => 'content',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $response = $this->callController(Change::class, $change->getID(), [
            'impactcontent' => '<p>Impact</p>',
        ]);

        $data = $this->getData($response);
        $this->assertTrue($data['success']);
        $this->assertFalse($data['reload']);

        $this->assertTrue($change->getFromDB($change->getID()));
        $this->assertSame('<p>Impact</p>', $change->fields['impactcontent']);
    }

    public function testRequiresUpdateRight(): void
    {
        $this->login();
        $ticket = $this->createTicket();
        $this->login('post-only', 'postonly');

        $this->expectException(AccessDeniedHttpException::class);
        $this->callController(Ticket::class, $ticket->getID(), ['urgency' => 5]);
    }

    public function testUnknownItem(): void
    {
        $this->login();

        $this->expectException(NotFoundHttpException::class);
        $this->callController(Ticket::class, 999999, ['urgency' => 5]);
    }

    private function createTicket(): Ticket
    {
        return $this->createItem(Ticket::class, [
            'name'        => 'Ticket for autosave controller',
            'content'     => 'content',
            'entities_id' => $this->getTestRootEntity(true),
            'urgency'     => 3,
            'impact'      => 3,
        ]);
    }

    /**
     * @param class-string<\CommonITILObject> $itemtype
     * @param array<string, mixed> $parameters
     */
    private function callController(string $itemtype, int $id, array $parameters): JsonResponse
    {
        $request = new Request(request: $parameters);
        $request->setMethod(Request::METHOD_POST);

        return (new AutosaveController())($itemtype, $id, $request);
    }

    /**
     * @return array<string, mixed>
     */
    private function getData(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true);
    }
}
