<?php

/*
 * Spanish validation messages (Laravel only ships English). Rules that are not listed here fall back
 * to the English text of the framework.
 */
return [
    'accepted' => 'Debes aceptar :attribute.',
    'after' => ':attribute debe ser una fecha posterior a :date.',
    'after_or_equal' => ':attribute debe ser una fecha igual o posterior a :date.',
    'array' => ':attribute debe ser una lista.',
    'before' => ':attribute debe ser una fecha anterior a :date.',
    'before_or_equal' => ':attribute debe ser una fecha igual o anterior a :date.',
    'between' => [
        'numeric' => ':attribute debe estar entre :min y :max.',
        'string' => ':attribute debe tener entre :min y :max caracteres.',
    ],
    'boolean' => ':attribute debe ser verdadero o falso.',
    'confirmed' => 'La confirmación de :attribute no coincide.',
    'current_password' => 'La contraseña no es correcta.',
    'date' => ':attribute no es una fecha válida.',
    'date_format' => ':attribute no tiene el formato :format.',
    'digits' => ':attribute debe tener :digits dígitos.',
    'digits_between' => ':attribute debe tener entre :min y :max dígitos.',
    'email' => ':attribute debe ser un correo electrónico válido.',
    'enum' => 'El valor elegido en :attribute no es válido.',
    'exists' => 'El valor elegido en :attribute no es válido.',
    'in' => 'El valor elegido en :attribute no es válido.',
    'integer' => ':attribute debe ser un número entero.',
    'max' => [
        'numeric' => ':attribute no puede ser mayor que :max.',
        'string' => ':attribute no puede tener más de :max caracteres.',
    ],
    'min' => [
        'numeric' => ':attribute debe ser al menos :min.',
        'string' => ':attribute debe tener al menos :min caracteres.',
    ],
    'not_in' => 'El valor elegido en :attribute no es válido.',
    'numeric' => ':attribute debe ser un número.',
    'regex' => 'El formato de :attribute no es válido.',
    'required' => 'Este campo es obligatorio.',
    'required_if' => 'Este campo es obligatorio.',
    'required_with' => 'Este campo es obligatorio.',
    'same' => ':attribute y :other deben coincidir.',
    'string' => ':attribute debe ser texto.',
    'unique' => ':attribute ya está en uso.',

    'different' => ':attribute y :other deben ser diferentes.',
];
