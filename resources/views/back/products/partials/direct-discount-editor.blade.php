{{-- Website-owned, scheduled direct discount. Never nest a form in the product form. --}}
@can('products.update')
@if($directDiscountProduct->isPhysical())
@php
    $ddVariants = $directDiscountProduct->prices()->with('get_attributes')->orderBy('id')->get();
    $ddRoundAmount = $directDiscountProduct->rounding_amount === 'default' ? option('default_rounding_amount','no') : $directDiscountProduct->rounding_amount;
    $ddRoundType = $directDiscountProduct->rounding_type === 'default' ? option('default_rounding_type','close') : $directDiscountProduct->rounding_type;
    $ddRows = $ddVariants->map(function ($v) {
        $mode = $v->site_discount_mode ?: (in_array($v->direct_discount_mode,['fixed_amount','fixed_final'],true) ? $v->direct_discount_mode : 'percent');
        $value = $v->site_discount_mode ? $v->site_discount_value : ($mode === 'percent' ? $v->getRawOriginal('discount') : $v->direct_discount_value);
        $start = $v->site_discount_starts_at;
        $end = $v->site_discount_mode ? $v->site_discount_ends_at : $v->discount_expire_at;
        return [
            'id'=>(int)$v->id,
            'name'=>$v->variant_name ?: ($v->get_attributes->pluck('name')->filter()->implode(' - ') ?: 'تنوع اصلی محصول'),
            'base'=>(float)$v->regularPrice(), 'raw'=>(int)$v->regular_price,
            'mode'=>$mode, 'value'=>(int)$value,
            'start'=>$start ? \Morilog\Jalali\Jalalian::fromCarbon($start)->format('Y/m/d H:i') : '',
            'end'=>$end ? \Morilog\Jalali\Jalalian::fromCarbon($end)->format('Y/m/d H:i') : '',
        ];
    })->values();
    $ddOld = ['scope'=>old('scope'),'price_id'=>old('price_id'),'mode'=>old('mode'),'value'=>old('value'),'start'=>old('site_discount_starts_at'),'end'=>old('site_discount_ends_at')];
@endphp
<section class="apf-card apf-side-card" id="ariya-direct-discount-editor" dir="rtl" aria-label="تخفیف قیمت">
    <div class="apf-card-title"><span></span><h4>تخفیف قیمت</h4></div>
    @foreach (['ariya_direct_discount_saved','ariya_bulk_direct_discount_saved'] as $ddMessage)
        @if(session($ddMessage))<div class="alert alert-success" role="status">{{ session($ddMessage) }}</div>@endif
    @endforeach
    @if($errors->has('price_id') || $errors->has('mode') || $errors->has('value') || $errors->has('site_discount_starts_at') || $errors->has('site_discount_ends_at'))
        <div class="alert alert-danger" role="alert">
            @foreach(['price_id','mode','value','site_discount_starts_at','site_discount_ends_at'] as $ddField)
                @foreach($errors->get($ddField) as $ddError)<div>{{ $ddError }}</div>@endforeach
            @endforeach
        </div>
    @endif
    @if($ddVariants->isEmpty())
        <p class="text-muted mb-0">برای این محصول تنوع قیمت فعال وجود ندارد.</p>
    @else
        <div class="form-group">
            <label for="ariya-dd-scope">اعمال روی</label>
            <select id="ariya-dd-scope" class="form-control" form="ariya-price-discount-form" name="scope">
                @if($ddVariants->count() > 1)<option value="all">تمام تنوع‌ها</option>@endif
                <option value="single">تنوع انتخابی</option>
            </select>
        </div>
        <div class="form-group" id="ariya-dd-variant-group" @if($ddVariants->count()>1) hidden @endif>
            <label for="ariya-dd-variant">انتخاب تنوع</label>
            <select class="form-control" id="ariya-dd-variant" name="price_id" form="ariya-price-discount-form">
                @foreach($ddRows as $ddRow)
                    <option value="{{ $ddRow['id'] }}">{{ $ddRow['name'] }} — {{ number_format($ddRow['base']) }} تومان</option>
                @endforeach
            </select>
        </div>
        <div class="form-group">
            <label for="ariya-dd-mode">نوع تخفیف</label>
            <select id="ariya-dd-mode" class="form-control" form="ariya-price-discount-form" name="mode" required>
                <option value="percent">درصد تخفیف</option>
                <option value="fixed_amount">مبلغ ثابت تخفیف</option>
                <option value="fixed_final">قیمت نهایی ثابت</option>
            </select>
        </div>
        <div class="form-group">
            <label for="ariya-dd-value" id="ariya-dd-value-label">درصد تخفیف (%)</label>
            <input id="ariya-dd-value" type="number" class="form-control" form="ariya-price-discount-form" name="value" min="0" max="99" step="1" value="0" required>
        </div>
        <div class="form-group">
            <label for="ariya-dd-start">شروع تخفیف <span class="text-danger">*</span></label>
            <input id="ariya-dd-start" type="text" class="form-control ariya-dd-jalali ltr" form="ariya-price-discount-form" name="site_discount_starts_at" placeholder="۱۴۰۵/۰۹/۲۸ ۱۰:۰۰" maxlength="24" autocomplete="off" required>
        </div>
        <div class="form-group">
            <label for="ariya-dd-end">پایان تخفیف <span class="text-danger">*</span></label>
            <input id="ariya-dd-end" type="text" class="form-control ariya-dd-jalali ltr" form="ariya-price-discount-form" name="site_discount_ends_at" placeholder="۱۴۰۵/۱۰/۰۲ ۲۳:۵۹" maxlength="24" autocomplete="off" required>
        </div>
        <div class="ariya-dd-preview mb-2" aria-live="polite">
            <div class="text-muted small">قیمت پایه</div>
            <strong id="ariya-dd-base">—</strong>
            <div class="text-muted small mt-1">قیمت نهایی پس از تخفیف</div>
            <strong class="text-success" id="ariya-dd-final">—</strong>
            <div class="small mt-1" id="ariya-dd-amount"></div>
            <div class="small mt-1" id="ariya-dd-note"></div>
        </div>
        <button id="ariya-dd-submit" class="btn btn-primary btn-block" type="submit" form="ariya-price-discount-form" disabled>ثبت تخفیف</button>
        <small class="text-muted d-block mt-1">برای حذف تخفیف، درصد یا مبلغ تخفیف را صفر کنید. ثبت روی همه تنوع‌ها، قوانین قبلی آن‌ها را جایگزین می‌کند.</small>
        <small class="text-muted d-block mt-1">قیمت پایه و موجودی تغییر نمی‌کنند. کمپین‌های مستقل فروش همچنان ممکن است قیمت مؤثر را تغییر دهند.</small>
        @push('scripts')
        <script>
        (function(){
            var form=document.getElementById('ariya-price-discount-form');
            if(!form)return;
            var rows=@json($ddRows), step=Number(@json($ddRoundAmount))||0, roundType=@json($ddRoundType);
            var scope=document.getElementById('ariya-dd-scope'), variant=document.getElementById('ariya-dd-variant'), group=document.getElementById('ariya-dd-variant-group');
            var mode=document.getElementById('ariya-dd-mode'), value=document.getElementById('ariya-dd-value'), label=document.getElementById('ariya-dd-value-label');
            var start=document.getElementById('ariya-dd-start'), end=document.getElementById('ariya-dd-end'), submit=document.getElementById('ariya-dd-submit');
            var base=document.getElementById('ariya-dd-base'), final=document.getElementById('ariya-dd-final'), note=document.getElementById('ariya-dd-note'), savings=document.getElementById('ariya-dd-amount');
            var singleAction=form.action, allAction=form.dataset.allAction;
            var old=@json($ddOld);
            function selected(){return scope.value==='all'?rows:rows.filter(function(r){return String(r.id)===variant.value;});}
            function number(n){return n.toLocaleString('fa-IR');}
            function range(values){var a=Math.min.apply(null,values),b=Math.max.apply(null,values);return number(a)+(a===b?'':' تا '+number(b))+' تومان';}
            function roundRaw(raw){var x=raw/10;if([100,1000,10000,100000].indexOf(step)<0)return x;return (roundType==='up'?Math.ceil(x/step):roundType==='down'?Math.floor(x/step):Math.round(x/step))*step;}
            function quote(r,m,v){return m==='percent'?roundRaw(Math.round(r.raw*(100-v)/100)):m==='fixed_amount'?Math.round(r.base)-v:v;}
            function render(){
                var list=selected(), m=mode.value, v=Number(value.value), removing=(m!=='fixed_final'&&v===0);
                var valid=list.length>0&&value.value.trim()!==''&&Number.isSafeInteger(v)&&v>=0&&v<=999999999;
                label.textContent=m==='percent'?'درصد تخفیف (%)':m==='fixed_amount'?'مبلغ تخفیف (تومان)':'قیمت نهایی (تومان)';
                value.min=m==='fixed_final'?'1':'0';value.max=m==='percent'?'99':'999999999';
                start.required=end.required=!removing;
                group.hidden=scope.value==='all';variant.disabled=scope.value==='all';
                var prices=list.map(function(r){return removing?r.base:quote(r,m,v);});
                valid=valid&&(removing||((m!=='percent'||v<=99)&&list.every(function(r,i){return r.raw>0&&r.base>0&&prices[i]>0&&prices[i]<r.base&&(m==='percent'||v<Math.round(r.base));})));
                base.textContent=list.length?range(list.map(function(r){return r.base;})):'—';
                final.textContent=valid?range(prices):'—';
                savings.textContent=valid?'مبلغ کاهش: '+range(list.map(function(r,i){return r.base-prices[i];})):'';
                note.textContent=valid?(removing?'با ثبت مقدار صفر، تخفیف این تنوع‌ها حذف می‌شود.':'قیمت نهایی در بازه انتخاب‌شده اعمال می‌شود.'):'مقدار تخفیف باید برای تمام تنوع‌های انتخاب‌شده معتبر باشد.';
                submit.disabled=!valid;
                form.action=scope.value==='all'?allAction:singleAction;
            }
            function load(){
                var list=selected(), r=list[0];
                var uniform=r&&list.every(function(x){return x.mode===r.mode&&x.value===r.value&&x.start===r.start&&x.end===r.end;});
                mode.value=uniform?r.mode:'percent';value.value=uniform?r.value:0;
                start.value=uniform?r.start:'';end.value=uniform?r.end:'';
                render();
            }
            scope.addEventListener('change',load);variant.addEventListener('change',load);
            mode.addEventListener('change',function(){value.value=mode.value==='fixed_final'?'':0;render();});
            value.addEventListener('input',render);start.addEventListener('change',render);end.addEventListener('change',render);
            form.addEventListener('submit',function(e){
                render();
                if(submit.disabled||form.dataset.ariyaBusy==='1'){e.preventDefault();return;}
                if(scope.value==='all'&&!window.confirm('تخفیف تمام تنوع‌های این محصول جایگزین شود؟')){e.preventDefault();return;}
                form.dataset.ariyaBusy='1';
            });
            if(old.scope&&Array.from(scope.options).some(function(o){return o.value===old.scope;}))scope.value=old.scope;
            if(old.price_id)variant.value=String(old.price_id);
            if(!variant.value)variant.selectedIndex=0;
            load();
            if(old.mode&&['percent','fixed_amount','fixed_final'].indexOf(old.mode)>=0){mode.value=old.mode;value.value=old.value==null?'':old.value;start.value=old.start||'';end.value=old.end||'';render();}
            if(window.jQuery){window.jQuery(function($){
                if(!$.fn.pDatepicker)return;
                $('#ariya-direct-discount-editor .ariya-dd-jalali').each(function(){
                    $(this).pDatepicker({format:'YYYY/MM/DD HH:mm',timePicker:{enabled:true,meridian:{enabled:false},second:{enabled:false}},toolbox:{calendarSwitch:{enabled:false}},initialValue:false,autoClose:false});
                });
            });}
        })();
        </script>
        @endpush
    @endif
</section>
@endif
@endcan
