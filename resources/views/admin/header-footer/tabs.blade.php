<nav class="hf-tabs" aria-label="Chọn phần giao diện website">
    @if(auth()->user()->hasAdminPermission('header.manage'))
        <a href="{{ route('admin.header-footer.index') }}" @if($section === 'header') class="is-active" aria-current="page" @endif>
            @include('admin.partials.icon', ['name'=>'panel-top', 'size'=>18]) Header
        </a>
    @endif
    @if(auth()->user()->hasAdminPermission('footer.manage'))
        <a href="{{ route('admin.footer.edit') }}" @if($section === 'footer') class="is-active" aria-current="page" @endif>
            @include('admin.partials.icon', ['name'=>'panel-bottom', 'size'=>18]) Footer
        </a>
    @endif
</nav>
