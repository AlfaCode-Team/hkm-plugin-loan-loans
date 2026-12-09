<?php

declare(strict_types=1);

namespace Plugins\LoanLoans\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\LoanLoans\API\Contracts\LoanServiceContract;

/** Translation only: request in, service call, response out. */
final class LoanController
{
    public function __construct(
        private readonly LoanServiceContract $loans,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->loans->list($request->queryAll()));
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->loans->show((int) $id));
    }

    public function installments(Request $request, string $id): Response
    {
        return Response::json($this->loans->installments((int) $id));
    }

    public function timeline(Request $request, string $id): Response
    {
        return Response::json($this->loans->timeline((int) $id));
    }

    public function position(Request $request, string $id): Response
    {
        return Response::json($this->loans->position((int) $id));
    }

    public function accruePenalties(Request $request, string $id): Response
    {
        $asOf = $request->input('as_of');

        return Response::json($this->loans->accruePenalties((int) $id, is_string($asOf) ? $asOf : null));
    }

    public function eligibility(Request $request): Response
    {
        return Response::json($this->loans->eligibility($request->queryAll()));
    }

    public function quote(Request $request): Response
    {
        return Response::json($this->loans->quote($request->all()));
    }

    public function store(Request $request): Response
    {
        return Response::json($this->loans->create($request->all()), 201);
    }

    public function update(Request $request, string $id): Response
    {
        return Response::json($this->loans->update((int) $id, $request->all()));
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->loans->delete((int) $id);

        return Response::empty(204);
    }

    public function markLate(Request $request, string $id): Response
    {
        return Response::json($this->loans->markLate((int) $id));
    }

    public function cure(Request $request, string $id): Response
    {
        return Response::json($this->loans->cure((int) $id));
    }

    public function markPaid(Request $request, string $id): Response
    {
        return Response::json($this->loans->markPaid((int) $id));
    }

    public function close(Request $request, string $id): Response
    {
        return Response::json($this->loans->close((int) $id));
    }

    public function flagForReview(Request $request, string $id): Response
    {
        return Response::json($this->loans->flagForReview((int) $id, $request->string('reason')));
    }

    public function clearReview(Request $request, string $id): Response
    {
        return Response::json($this->loans->clearReview((int) $id, $request->string('note')));
    }
}
