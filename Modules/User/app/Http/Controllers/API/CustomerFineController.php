<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use App\Services\Fines\CustomerFineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class CustomerFineController
{
    public function __construct(private CustomerFineService $fines) {}

    public function summary(Request $request): JsonResponse
    {
        return $this->respond($this->fines->summary((int) $request->user()->id));
    }

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['status' => ['nullable', 'in:due,paid,cancelled']]);
        $query = DB::table('customer_fines')->where('user_id', $request->user()->id);
        if (isset($input['status'])) {
            $input['status'] === 'cancelled'
                ? $query->whereIn('status', ['cancelled', 'exempt'])
                : $query->where('status', $input['status']);
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(20);
        return $this->respond(['items' => $page->getCollection()->map(fn ($row) => $this->fines->publicFine($row))->values(),
            'nextPage' => $page->hasMorePages() ? $page->currentPage() + 1 : null]);
    }

    public function show(Request $request, int $fine): JsonResponse
    {
        $row = DB::table('customer_fines')->where('id', $fine)->where('user_id', $request->user()->id)->first();
        abort_unless($row, 404);
        return $this->respond($this->fines->publicFine($row));
    }

    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate(['section' => ['required', 'in:restaurant,supermarket,cleaning'],
            'quoteId' => ['required', 'uuid'], 'decision' => ['required', 'in:pay,defer']]);
        return $this->respond($this->fines->quote((int) $request->user()->id, $data['section'], $data['quoteId'], $data['decision']));
    }

    private function respond(array $data): JsonResponse
    {
        return response()->json(['data' => $data], 200, ['Cache-Control' => 'private, no-store']);
    }
}
