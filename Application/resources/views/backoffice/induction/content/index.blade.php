@extends('layouts.backoffice')

@section('css_before')
    <link rel="stylesheet" href="{{ asset('js/plugins/datatables-bs5/css/dataTables.bootstrap5.min.css') }}">
    <link rel="stylesheet" href="{{ asset('js/plugins/datatables-buttons-bs5/css/buttons.bootstrap5.min.css') }}">
    <link rel="stylesheet" href="{{ asset('js/plugins/datatables-responsive-bs5/css/responsive.bootstrap5.min.css') }}">
@endsection

@section('js_after')
    <script src="{{ asset('js/plugins/datatables/dataTables.min.js') }}"></script>
    <script src="{{ asset('js/plugins/datatables-bs5/js/dataTables.bootstrap5.min.js') }}"></script>
    <script src="{{ asset('js/plugins/datatables-responsive/js/dataTables.responsive.min.js') }}"></script>
    <script src="{{ asset('js/plugins/datatables-responsive-bs5/js/responsive.bootstrap5.min.js') }}"></script>
    <script src="{{ asset('js/plugins/datatables-buttons/dataTables.buttons.min.js') }}"></script>
    <script src="{{ asset('js/pages/tables_datatables.js') }}"></script>
@endsection

@section('content')
<div class="content">
    <h2 class="content-heading">Documentación - Contenidos</h2>

    @include('backoffice.induction._alerts')

    <div class="block">
        <div class="block-header block-header-default">
            <h3 class="block-title">Registros</h3>
            <div class="block-options">
                <a href="{{ route('induction.contents.create') }}" class="btn btn-sm btn-primary">
                    <i class="fa fa-plus"></i> Nuevo Registro
                </a>
            </div>
        </div>
        <div class="block-content block-content-full">
            <table class="table table-bordered table-striped table-vcenter js-dataTable-responsive">
                <thead>
                    <tr>
                        <th data-priority="1">Título</th>
                        <th data-priority="6">Categoría / Subcategoría</th>
                        <th class="text-center" data-priority="5">Tipo</th>
                        <th class="text-center" data-priority="10">Origen</th>
                        <th data-priority="7">Destinatario</th>
                        <th class="text-center" data-priority="9">Tiempo (seg)</th>
                        <th class="text-center" data-priority="4">Visualización</th>
                        <th class="text-center" data-priority="8">Obligatorio</th>
                        <th class="text-center" data-priority="3">Estatus</th>
                        <th class="text-center text-nowrap" data-priority="2"> - </th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($contents as $content)
                        <tr>
                            <td>{{ $content->title }}</td>
                            <td>{{ $content->subcategory->category->name ?? 'N/A' }} / {{ $content->subcategory->name ?? 'N/A' }}</td>
                            <td class="text-center text-nowrap">
                                @if($content->type === 'pdf')
                                    <span class="badge bg-danger"><i class="fa fa-file-pdf"></i> PDF</span>
                                    @if($content->has_watermark)
                                        <span class="badge bg-dark ms-1" title="Con marca de agua"><i class="fa fa-stamp"></i></span>
                                    @endif
                                @else
                                    <span class="badge bg-info"><i class="fa fa-video"></i> VIDEO</span>
                                @endif
                            </td>
                            <td class="text-center">
                                @if($content->is_external)
                                    <a href="{{ $content->url }}" target="_blank" rel="noopener" class="badge bg-warning text-dark"><i class="fa fa-link"></i> ENLACE</a>
                                @else
                                    <a href="{{ route('dashboard.corporate-contents.view', $content->id) }}" target="_blank" class="badge bg-secondary"><i class="fa fa-file"></i> ARCHIVO</a>
                                @endif
                            </td>
                            <td>
                                @if($content->target_user_id && $content->targetUser)
                                    <span class="badge bg-info">
                                        <i class="fa fa-user me-1"></i>{{ ucwords(mb_strtolower($content->targetUser->name)) }}
                                    </span>
                                @else
                                    @php
                                        $visibleRoles = Auth::user()->hasRole('developer')
                                            ? $content->roles
                                            : $content->roles->where('slug', '!=', 'developer');
                                    @endphp
                                    <div class="d-flex flex-wrap gap-1" style="max-width: 220px;">
                                        @forelse($visibleRoles as $role)
                                            <span class="badge bg-secondary">{{ $role->name }}</span>
                                        @empty
                                            <span class="text-muted">Todos los roles</span>
                                        @endforelse
                                    </div>
                                @endif
                            </td>
                            <td class="text-center">{{ $content->required_time_seconds }}</td>
                            <td class="text-center" data-order="{{ $content->viewed_count }}">
                                <a href="{{ route('induction.contents.viewers', $content->id) }}" class="text-decoration-none d-inline-flex flex-column align-items-center gap-1" title="Ver detalle de visualización">
                                    <span class="badge bg-success">{{ $content->viewed_count }} vistos</span>
                                    <span class="badge bg-warning text-dark">{{ max($content->recipients_count - $content->viewed_count, 0) }} pendientes</span>
                                </a>
                            </td>
                            <td class="text-center">
                                @if($content->is_mandatory)
                                    <span class="badge bg-primary">SÍ</span>
                                @else
                                    <span class="badge bg-secondary">NO</span>
                                @endif
                            </td>
                            <td class="text-center">
                                @if($content->is_active)
                                    <span class="badge bg-primary">ACTIVO</span>
                                @else
                                    <span class="badge bg-danger">INACTIVO</span>
                                @endif
                            </td>
                            <td class="text-center text-nowrap">
                                <a href="{{ route('induction.contents.edit', $content->id) }}" class="btn btn-sm btn-secondary" title="Editar">
                                    <i class="fas fa-edit"></i>
                                </a>

                                <a href="{{ route('induction.contents.viewers', $content->id) }}" class="btn btn-sm btn-info" title="Quién vio / pendientes">
                                    <i class="fas fa-users"></i>
                                </a>

                                <form action="{{ route('induction.contents.destroy', $content->id) }}" method="POST" class="d-inline" onsubmit="return confirm('¿Eliminar este contenido? Si ya tiene progreso de usuarios, será inactivado en su lugar.')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-danger" title="Eliminar">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@stop