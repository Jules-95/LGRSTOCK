<?php

require_once __DIR__ . '/../Models/Product.php';

class ImportController
{
    private PDO $pdo;
    private Product $productModel;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->productModel = new Product($pdo);
    }

    public function import(): void
    {
        if (!isset($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) {
            $this->sendResponse(400, true, 'Aucun fichier reçu ou erreur d\'upload');
            return;
        }

        // Vérification du type MIME réel du fichier coté serveur 
        // $_FILES['type'] vient du navigateur et peut être falsifié
        // finfo lit le contenu réel du fichier indépendament de son extension
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($_FILES['csv']['tmp_name']);
        $allowedMimes = ['text/plain', 'text/csv', 'application/csv'];

        if (!in_array($mimeType, $allowedMimes)) {
            $this->sendResponse(400, true, 'Format invalide - seuls les fichiers CSV sont acceptés');
            return;
        }

        // Vérification de l'extension - text/plain et text/csv ont le même MIME
        // Il faut donc bloquer les .txt et donc l'extension
        $extension = strtolower(pathinfo($_FILES['csv']['name'], PATHINFO_EXTENSION)); 
        if ($extension !== 'csv') {
            $this->sendResponse(400, true, 'Format invalide - Seuls les fichiers CSV sont acceptés');
            return;
        }

        // Vérification taille max 2Mo 
        if ($_FILES['csv']['size'] > 2 * 1024 * 1024) {
            $this->sendResponse(400, true, 'Fichier trop volumineux - Maximum 2Mo');
            return;
        }

        $filepath = $_FILES['csv']['tmp_name'];

        $handle = fopen($filepath, 'r');
        if (!$handle) {
            $this->sendResponse(500, true, 'Impossible de lire le fichier');
            return;
        }

        // Ignorer le BOM UTF-8 s'il est présent
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        // Lire la ligne d'en-tête
        $headers = fgetcsv($handle, 0, ';');
        if (!$headers) {
            fclose($handle);
            $this->sendResponse(400, true, 'Fichier CSV vide ou invalide');
            return;
        }

        // Normaliser les en-têtes (minuscules, sans espaces)
        $headers = array_map(fn($h) => mb_strtolower(trim($h), 'UTF-8'), $headers);

        // Mapping des noms de colonnes externes -> noms internes
        $mapping = [
            'libellé'           => 'libelle' , 
            'libellé article'   => 'libelle' ,
            'libelle article'   => 'libelle' ,
            'description'       => 'libelle' ,
            'code ean'          => 'ean' ,
            'code barre'        => 'ean' ,
            'quantité'          => 'quantite' ,
            'quantity'          => 'quantite' ,
            'stock'             => 'quantite' ,
            'stock local'       => 'quantite' ,
            'price'             => 'prix' ,
            'réf. fournisseur'  => 'ref_fournisseur' ,
            'ref. fournisseur'  => 'ref_fournisseur' ,
        ];

        $headers = array_map(fn($h) => $mapping[$h] ?? $h, $headers);

        // Colonnes internes attendues
        $knownColumns = ['ean', 'libelle', 'fournisseur', 'ref_fournisseur', 'prix', 'quantite'];

        // Colonnes présentes dans l'import mais non reconnues
        $unknownColumns = array_diff($headers, $knownColumns);
        $warnings = [];
        if (!empty($unknownColumns)) {
            $warnings[] = 'Colonnes ignorées : ' . implode(', ', $unknownColumns);
        }

        // Lire toutes les lignes
        $rows = []; // clé = numéro de ligne dans le fichier, pour les messages d'erreur
        $formatErrors = [];
        $line = 1; // ligne 1 = en-têtes

        while (($row = fgetcsv($handle, 0, ';')) !== false) {
            $line++;
            if (count(array_filter($row)) === 0) continue; // ignorer lignes vides

            // array_combine exige autant de valeurs que d'en-têtes
            if (count($row) !== count($headers)) {
                $formatErrors[] = "Ligne $line : " . count($row) . ' colonne(s) au lieu de ' . count($headers);
                continue;
            }

            $rows[$line] = array_combine($headers, array_map('trim', $row));
        }
        fclose($handle);

        if (!empty($formatErrors)) {
            $this->sendResponse(422, true, 'Aucun produit importé. Corrigez ces lignes dans le fichier, puis sélectionnez-le à nouveau :', $formatErrors);
            return;
        }

        // PASSE 1 — Validation
        $errors = $this->validate($rows);
        if (!empty($errors)) {
            $this->sendResponse(422, true, 'Aucun produit importé. Corrigez ces lignes dans le fichier, puis sélectionnez-le à nouveau :', $errors);
            return;
        }

        // À relever avant l'écriture : ensuite, l'ancien nom n'existe plus
        $warnings = array_merge($warnings, $this->detecterRenommages($rows));

        // PASSE 2 — Insertion (tout ou rien) dans le dépôt de l'admin connecté
        $depot = $_SESSION['magasin'] ?? null;

        try {
            $this->pdo->beginTransaction();
            $imported = $this->insertOrUpdate($rows, $depot);
            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            $this->sendResponse(400, true, 'Import annulé : ' . $e->getMessage());
            return;
        }

        $this->sendResponse(200, false, "$imported produit(s) importé(s) avec succès", $warnings);
    }

    private function validate(array $rows): array
    {
        $errors = [];
        $eansInFile = [];

        foreach ($rows as $line => $row) {
            // Un CSV ne contient que du texte : (float) et (int) changeraient "abc" en 0 sans erreur.
            // Contrôlé avant l'EAN pour signaler toutes les erreurs de la ligne en une fois.

            // Prix : vide, ou nombre positif (virgule acceptée)
            $prix = str_replace(',', '.', $row['prix'] ?? '');
            if ($prix !== '' && (!is_numeric($prix) || $prix < 0)) {
                $errors[] = "Ligne $line : prix invalide ({$row['prix']}) - nombre attendu, ex : 49,90";
            }

            // Quantité : vide, ou nombre entier positif
            $quantite = $row['quantite'] ?? '';
            if ($quantite !== '' && !ctype_digit($quantite)) {
                $errors[] = "Ligne $line : quantité invalide ($quantite) - nombre entier attendu, ex : 10";
            }

            $ean = trim($row['ean'] ?? '');

            // Si EAN a moins de 13 chiffres, on complète avec des 0 à gauche
            if (!empty($ean) && is_numeric($ean) && strlen($ean) < 13 ){
                $ean = str_pad($ean, 13, '0', STR_PAD_LEFT);
                $row['ean'] = $ean;
            }
            

            // EAN obligatoire
            if (empty($ean)) {
                $errors[] = "Ligne $line : EAN manquant";
                continue;
            }


            // EAN en doublon dans le fichier lui-même
            if (in_array($ean, $eansInFile)) {
                $errors[] = "Ligne $line : EAN $ean en doublon dans le fichier";
                continue;
            }

            // EAN doit être exactement de 13 chiffres
            if (!preg_match('/^\d{13}$/', $ean)) {
                $errors[] = "Ligne $line : EAN invalide ($ean) - doit contenir exactement 13 chiffres";
                continue;
            }

            $eansInFile[] = $ean;

            // Libellé obligatoire si EAN inconnu en base
            $existsInDb = $this->findIdByEan($ean) !== null;
            $libelle = trim($row['libelle'] ?? '');
            if (!$existsInDb && empty($libelle)) {
                $errors[] = "Ligne $line : libellé obligatoire pour un nouveau produit (EAN : $ean)";
            }
        }

        return $errors;
    }

    /**
     * Liste les produits existants dont le nom va changer avec l'import.
     * N'empêche pas l'import : sert à prévenir l'utilisateur (EAN partagé par erreur, par exemple).
     */
    private function detecterRenommages(array $rows): array
    {
        $renommages = [];
        $stmt = $this->pdo->prepare('SELECT libelle FROM products WHERE ean = :ean');

        foreach ($rows as $line => $row) {
            $ean     = str_pad($row['ean'], 13, '0', STR_PAD_LEFT);
            $nouveau = $row['libelle'] ?? '';
            if ($nouveau === '') continue; // pas de libellé dans le CSV : le nom ne change pas

            $stmt->execute([':ean' => $ean]);
            $ancien = $stmt->fetchColumn();

            // Produit connu + nom différent (sans tenir compte des majuscules)
            if ($ancien !== false && mb_strtolower($ancien, 'UTF-8') !== mb_strtolower($nouveau, 'UTF-8')) {
                $renommages[] = "Ligne $line : « $ancien » a été renommé en « $nouveau » (EAN : $ean)";
            }
        }

        return $renommages;
    }

    private function insertOrUpdate(array $rows, ?string $depot): int
    {
        $count = 0;

        foreach ($rows as $row) {
            $ean      = trim($row['ean']);
            // Padding automatique comme pour validate
            if (is_numeric($ean) && strlen($ean) < 13) {
                $ean = str_pad($ean, 13, '0', STR_PAD_LEFT);
            }

            $libelle  = trim($row['libelle'] ?? '');
            $fournisseur     = trim($row['fournisseur'] ?? '') ?: null;
            $ref_fournisseur = trim($row['ref_fournisseur'] ?? '') ?: null;
            $prix     = isset($row['prix']) && $row['prix'] !== '' ? (float) str_replace(',', '.', $row['prix']) : null;
            // null = colonne absente ou vide → on ne touche pas au stock
            $quantite = isset($row['quantite']) && $row['quantite'] !== '' ? (int) $row['quantite'] : null;

            $productId = $this->findIdByEan($ean);

            if ($productId !== null) {
                // Mise à jour — on ne touche qu'aux champs présents (le stock est géré plus bas)
                $fields = [];
                $params = [':ean' => $ean];

                if ($libelle !== '')       { $fields[] = 'libelle = :libelle';               $params[':libelle'] = $libelle; }
                if ($fournisseur !== null) { $fields[] = 'fournisseur = :fournisseur';         $params[':fournisseur'] = $fournisseur; }
                if ($ref_fournisseur !== null) { $fields[] = 'ref_fournisseur = :ref_fournisseur'; $params[':ref_fournisseur'] = $ref_fournisseur; }
                if ($prix !== null)        { $fields[] = 'prix = :prix';                      $params[':prix'] = $prix; }

                if (!empty($fields)) {
                    $sql = 'UPDATE products SET ' . implode(', ', $fields) . ' WHERE ean = :ean';
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->execute($params);
                }
            } else {
                // Insertion — le total est calculé depuis les dépôts juste après
                $stmt = $this->pdo->prepare(
                    'INSERT INTO products (ean, libelle, fournisseur, ref_fournisseur, prix)
                     VALUES (:ean, :libelle, :fournisseur, :ref_fournisseur, :prix)'
                );
                $stmt->execute([
                    ':ean'             => $ean,
                    ':libelle'         => $libelle,
                    ':fournisseur'     => $fournisseur,
                    ':ref_fournisseur' => $ref_fournisseur,
                    ':prix'            => $prix,
                ]);
                $productId = (int) $this->pdo->lastInsertId();
            }

            // Stock : dépôt de l'admin connecté + recalcul du total (méthodes du Model Product)
            if ($quantite !== null) {
                $this->productModel->poserStockDepot($productId, $depot, $quantite);
            }

            $count++;
        }

        return $count;
    }

    private function findIdByEan(string $ean): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM products WHERE ean = :ean');
        $stmt->execute([':ean' => $ean]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function sendResponse(int $status, bool $error, string $message, array $details = []): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode([
            'error'   => $error,
            'message' => $message,
            'details' => $details,
        ]);
    }
}