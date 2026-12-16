<?php

// الصفحة الرئيسية تحوّل إلى الواجهة المبنية في public/ui-sales-system
it('sends the home page to the interface', function () {
    $this->get('/')->assertRedirect('/ui-sales-system/');
});
