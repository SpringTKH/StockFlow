<?php

test('the health endpoint returns a successful response', function () {
    $response = $this->get('/api/health');

    $response->assertStatus(200);

    $response->assertJson([
        'status' => 'ok',
        'application' => 'StockFlow',
    ]);
});
