<div class="container my-auto">
    <div class="copyright text-center my-auto">
        <span>Copyright &copy; {{ env('APP_NAME') }} {{ date('Y') }}</span>
        @include('layout.partials.deploy-tag', ['releaseClass' => 'small text-muted mt-1'])
    </div>
</div>
