@extends('back.layouts.master')

@push('styles')
    <link rel="stylesheet" href="{{ asset('back/assets/css/pages/products-modern.css') }}?v=1">
    <style>
        /* Both columns follow the document scroll; no independent sidebar scroll. */
        #product-edit-form .apf-sidebar-column,
        #product-edit-form .apf-sticky-sidebar {
            position: static !important; top: auto !important; bottom: auto !important;
            height: auto !important; max-height: none !important; overflow: visible !important;
            align-self: flex-start;
        }
        #ariya-direct-discount-editor .form-group { margin-bottom: .85rem; }
        #ariya-direct-discount-editor .ariya-dd-preview { padding: .8rem; background: #f7f8fb; border: 1px solid #e8ebf2; border-radius: 6px; }
    </style>
@endpush

@section('content')
    <div class="app-content content">
        <div class="content-overlay"></div>
        <div class="header-navbar-shadow"></div>
        <div class="content-wrapper">
            <div class="content-header row">
                <div class="content-header-left col-12 mb-2">
                    <div class="breadcrumb-wrapper col-12">
                        <ol class="breadcrumb no-border">
                            <li class="breadcrumb-item">مدیریت</li>
                            <li class="breadcrumb-item">محصولات</li>
                            <li class="breadcrumb-item active">ویرایش محصول</li>
                        </ol>
                    </div>
                </div>
            </div>

            <div id="main-card" class="content-body">
                {{-- ARIYA_BULK_DISCOUNT_PRODUCT_PANEL_V1 --}}
                @include('back.bulk-discounts.product-panel', ['bulkProduct' => $product])
                {{-- Controls in the sidebar explicitly belong to this independent form. --}}
                @can('products.update')
                    @if($product->isPhysical())
                        <form id="ariya-price-discount-form" method="post" action="{{ route('admin.products.direct-discount.update', ['product' => $product->id]) }}" data-all-action="{{ route('admin.products.direct-discount.apply-all', ['product' => $product->id]) }}" autocomplete="off">
                            @csrf
                        </form>
                    @endif
                @endcan
                <form class="form" id="product-edit-form" action="{{ route('admin.products.update', ['product' => $product->id]) }}" data-redirect="{{ route('admin.products.index') }}" method="post">
                    @csrf
                    @method('put')
                    @include('back.products.partials.modern-form', [
                        'formProduct' => $product,
                        'isEdit' => true,
                    ])
                </form>

                <div id="form-progress" class="progress progress-bar-success progress-xl" style="display:none;">
                    <div class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width:0%">0%</div>
                </div>
            </div>
        </div>
    </div>

    @include('back.products.partials.specification-template')
    @include('back.products.partials.prices-template')
    @include('back.products.partials.files-template')
@endsection

@include('back.partials.plugins', ['plugins' => ['ckeditor', 'jquery-tagsinput', 'jquery.validate', 'jquery-ui', 'jquery-ui-sortable', 'dropzone', 'persian-datepicker']])

@php
    $help_videos = [config('general.video-helpes.products-create')];
@endphp

@push('scripts')
    <script>
        var mockImages = [];
        @foreach ($product->gallery()->orderBy('ordering')->orderBy('id')->get() as $image)
            mockImages.push({
                name: @json($image->image),
                galleryImage: true,
                type: 'image/jpeg',
                status: 'success',
                upload: { filename: @json($image->image) },
                prevFile: true,
                accepted: true,
                image: @json(media_url($image->image, '/no-image-product.png')),
                color_id: @json($image->color_id),
            });
        @endforeach

        var product = {{ $product->id }};
        var groupCount = {{ $product->specificationGroups->unique()->count() }};
        var specificationCount = {{ $product->specifications->unique()->count() }};
        var availableTypes = [
            @foreach ($specTypes as $spec_type)
                @json($spec_type->name),
            @endforeach
        ];
        var specifications_type_first_change = true;
        var priceCount = {{ $product->prices()->count() }};
        var filesCount = {{ $product->files()->count() }};
        var sizesCount = {{ $product->sizes()->count() }};
    </script>
    <script src="{{ asset('back/assets/js/pages/products/all.js') }}?v=14"></script>
    <script src="{{ asset('back/assets/js/pages/products/edit.js') }}?v=9"></script>
    <script src="{{ asset('back/assets/js/pages/products/modern-form.js') }}?v=1"></script>
@endpush
