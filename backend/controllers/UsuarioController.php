<?php
// Ejemplo de Clase Controller

class UsuarioController {

    // Función crear Usuario de Ejemplo
    public function crear(): void {
        $data = Request::json();

        $usuario = $this->service->crear($data);

        Response::json([
            'ok' => true,
            'data' => $usuario
        ], 201);
    }

}
