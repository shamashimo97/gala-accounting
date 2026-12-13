<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Services\Expenses\SupplierService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SupplierController extends Controller
{
    private const FIELDS = ['name', 'country', 'emirate', 'trn', 'address', 'email', 'notes', 'active'];

    public function index(): View
    {
        return view('suppliers.index', ['suppliers' => Supplier::withCount('expenses')->orderBy('name')->get()]);
    }

    public function create(): View
    {
        return view('suppliers.form', ['supplier' => new Supplier(['country' => 'AE', 'emirate' => 'Dubai', 'active' => true])]);
    }

    public function store(Request $request, SupplierService $suppliers): RedirectResponse
    {
        $supplier = $suppliers->save($request->only(self::FIELDS));

        return redirect()->route('suppliers.index')->with('status', "Supplier {$supplier->name} added.");
    }

    public function edit(Supplier $supplier): View
    {
        return view('suppliers.form', ['supplier' => $supplier]);
    }

    public function update(Request $request, Supplier $supplier, SupplierService $suppliers): RedirectResponse
    {
        $suppliers->save($request->only(self::FIELDS) + ['active' => false], $supplier);

        return redirect()->route('suppliers.index')->with('status', 'Supplier updated.');
    }
}
