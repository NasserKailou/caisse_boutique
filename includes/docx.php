<?php
/**
 * Générateur Word (.docx) minimal, sans dépendance (ZipArchive + WordprocessingML).
 * Sert aux factures clients exportées en Word et aux formulaires DGI.
 *
 *   $d = new Docx();
 *   $d->p('Titre', ['b' => true, 'sz' => 16, 'align' => 'center']);
 *   $d->p([['t' => 'Gras : ', 'b' => true], 'texte normal']);
 *   $d->table([['A', 'B'], ['1', '2']], ['widths' => [3000, 6000], 'header' => true]);
 *   $d->image($png, 4.0);                    // largeur en cm (hauteur proportionnelle)
 *   file_put_contents('x.docx', $d->contenu());
 *
 * Texte : chaîne, ou liste de « runs » : chaîne | ['t' => texte, 'b', 'i', 'u', 'sz' (pt), 'color', 'font', 'br' => true]
 * Cellule : texte / runs, ou ['c' => texte|runs|['paras' => [...]], 'fill', 'align', 'span', 'valign', 'b']
 */
declare(strict_types=1);

final class Docx
{
    private array $corps = [];
    private array $medias = [];          // rId => [nom, octets]
    private int $nImg = 0;
    private string $pied = '';
    private string $police = 'Calibri';
    private int $taille = 10;            // pt
    /** Marges en twips (1 cm = 567). */
    private array $marges = ['h' => 850, 'b' => 850, 'g' => 907, 'd' => 907];
    private bool $paysage = false;

    public function __construct(array $o = [])
    {
        $this->police = $o['police'] ?? $this->police;
        $this->taille = $o['taille'] ?? $this->taille;
        if (isset($o['marges'])) $this->marges = $o['marges'] + $this->marges;
    }

    /** Largeur utile de la page A4 en twips. */
    public function largeurUtile(): int
    {
        return ($this->paysage ? 16838 : 11906) - $this->marges['g'] - $this->marges['d'];
    }

    public function piedDePage(string $texte): self
    {
        $this->pied = $texte;
        return $this;
    }

    // ------------------------------------------------------------------
    //  Contenu
    // ------------------------------------------------------------------
    public function p(string|array $texte = '', array $o = []): self
    {
        $this->corps[] = $this->para($texte, $o);
        return $this;
    }

    /** Titre de section : texte gras sur fond coloré. */
    public function titre(string $texte, array $o = []): self
    {
        return $this->p([['t' => $texte, 'b' => true, 'sz' => $o['sz'] ?? 11, 'color' => $o['color'] ?? 'FFFFFF']],
                        ['fill' => $o['fill'] ?? '1F4E79', 'after' => 80, 'before' => 160, 'keep' => true] + $o);
    }

    /** Termine la section en cours ; la suivante est en paysage ou en portrait. */
    public function section(bool $paysage): self
    {
        $this->corps[] = '<w:p><w:pPr><w:spacing w:after="0"/>' . $this->sectPr() . '</w:pPr></w:p>';
        $this->paysage = $paysage;
        return $this;
    }

    public function saut(): self
    {
        $this->corps[] = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
        return $this;
    }

    public function vide(int $n = 1): self
    {
        for ($i = 0; $i < $n; $i++) $this->corps[] = '<w:p><w:pPr><w:spacing w:after="0"/></w:pPr></w:p>';
        return $this;
    }

    /**
     * @param list<list<mixed>> $lignes
     * @param array $o widths (twips), header (1re ligne grisée), borders (bool), fill_header, sz, align (par colonne)
     */
    public function table(array $lignes, array $o = []): self
    {
        $this->corps[] = $this->tableXml($lignes, $o);
        return $this;
    }

    /** Image PNG / JPEG insérée dans un paragraphe. */
    public function image(string $octets, float $largeurCm, array $o = []): self
    {
        $this->corps[] = $this->para([$this->runImage($octets, $largeurCm, $o['hauteurCm'] ?? null)], $o);
        return $this;
    }

    /** Run image utilisable dans un paragraphe ou une cellule. */
    public function runImage(string $octets, float $largeurCm, ?float $hauteurCm = null): array
    {
        return ['img' => $this->media($octets, $largeurCm, $hauteurCm)];
    }

    // ------------------------------------------------------------------
    //  Fichier
    // ------------------------------------------------------------------
    public function contenu(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        $this->enregistrer($tmp);
        $s = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $s;
    }

    public function enregistrer(string $chemin): void
    {
        $z = new ZipArchive();
        if ($z->open($chemin, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Impossible de créer $chemin");
        }
        $z->addFromString('[Content_Types].xml', $this->contentTypes());
        $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>');
        $z->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:creator>kobi-Soft</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created>'
            . '</cp:coreProperties>');
        $z->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>kobi-Soft</Application></Properties>');
        $z->addFromString('word/styles.xml', $this->styles());
        $z->addFromString('word/document.xml', $this->document());
        $z->addFromString('word/_rels/document.xml.rels', $this->relations());
        if ($this->pied !== '') $z->addFromString('word/footer1.xml', $this->footer());
        foreach ($this->medias as [$nom, $octets]) $z->addFromString("word/media/$nom", $octets);
        $z->close();
    }

    // ------------------------------------------------------------------
    //  XML
    // ------------------------------------------------------------------
    private static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function para(string|array $texte, array $o = []): string
    {
        $pPr = '';
        if (!empty($o['style'])) $pPr .= '<w:pStyle w:val="' . $o['style'] . '"/>';
        if (!empty($o['keep'])) $pPr .= '<w:keepNext/>';
        if (!empty($o['border'])) {
            $pPr .= '<w:pBdr><w:top w:val="single" w:sz="6" w:space="2" w:color="' . $o['border'] . '"/>'
                  . '<w:bottom w:val="single" w:sz="6" w:space="2" w:color="' . $o['border'] . '"/></w:pBdr>';
        }
        if (!empty($o['fill'])) $pPr .= '<w:shd w:val="clear" w:color="auto" w:fill="' . $o['fill'] . '"/>';
        $pPr .= '<w:spacing w:before="' . (int) ($o['before'] ?? 0) . '" w:after="' . (int) ($o['after'] ?? 60) . '"'
              . (isset($o['line']) ? ' w:line="' . (int) $o['line'] . '" w:lineRule="auto"' : '') . '/>';
        if (isset($o['indent'])) $pPr .= '<w:ind w:left="' . (int) $o['indent'] . '"/>';
        if (!empty($o['align'])) $pPr .= '<w:jc w:val="' . ['center' => 'center', 'right' => 'right', 'justify' => 'both', 'left' => 'left'][$o['align']] . '"/>';
        $runs = is_array($texte) && !isset($texte['t']) && !isset($texte['img']) ? $texte : [$texte];
        $xml = '';
        foreach ($runs as $r) $xml .= $this->run($r, $o);
        return '<w:p><w:pPr>' . $pPr . '</w:pPr>' . $xml . '</w:p>';
    }

    private function run(string|array $r, array $defaut = []): string
    {
        if (is_string($r)) $r = ['t' => $r];
        if (isset($r['img'])) return $r['img'];
        $r += array_filter(array_intersect_key($defaut, array_flip(['b', 'i', 'u', 'sz', 'color', 'font'])), fn($v) => $v !== null);
        $rPr = '';
        if (!empty($r['font'])) $rPr .= '<w:rFonts w:ascii="' . $r['font'] . '" w:hAnsi="' . $r['font'] . '" w:cs="' . $r['font'] . '"/>';
        if (!empty($r['b'])) $rPr .= '<w:b/>';
        if (!empty($r['i'])) $rPr .= '<w:i/>';
        if (!empty($r['u'])) $rPr .= '<w:u w:val="single"/>';
        if (!empty($r['color'])) $rPr .= '<w:color w:val="' . $r['color'] . '"/>';
        if (!empty($r['sz'])) $rPr .= '<w:sz w:val="' . (int) round($r['sz'] * 2) . '"/><w:szCs w:val="' . (int) round($r['sz'] * 2) . '"/>';
        if (!empty($r['hl'])) $rPr .= '<w:shd w:val="clear" w:color="auto" w:fill="' . $r['hl'] . '"/>';
        $out = '';
        foreach (explode("\n", (string) ($r['t'] ?? '')) as $i => $t) {
            if ($i > 0) $out .= '<w:br/>';
            $out .= '<w:t xml:space="preserve">' . self::x($t) . '</w:t>';
        }
        if (!empty($r['br'])) $out .= '<w:br/>';
        return '<w:r>' . ($rPr ? "<w:rPr>$rPr</w:rPr>" : '') . $out . '</w:r>';
    }

    private function tableXml(array $lignes, array $o): string
    {
        $nbCol = 0;
        foreach ($lignes as $l) {
            $n = 0;
            foreach ($l as $c) $n += is_array($c) && isset($c['span']) ? (int) $c['span'] : 1;
            $nbCol = max($nbCol, $n);
        }
        $largeur = $o['largeur'] ?? $this->largeurUtile();
        $widths = $o['widths'] ?? array_fill(0, $nbCol, intdiv($largeur, max(1, $nbCol)));
        $cotes = ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'];
        $bord = ($o['borders'] ?? true)
            ? '<w:tblBorders>' . implode('', array_map(fn($b) => "<w:$b w:val=\"single\" w:sz=\"4\" w:space=\"0\" w:color=\"" . ($o['couleur_bord'] ?? '808080') . '"/>', $cotes)) . '</w:tblBorders>'
            : '<w:tblBorders>' . implode('', array_map(fn($b) => "<w:$b w:val=\"nil\"/>", $cotes)) . '</w:tblBorders>';
        $pad = (int) ($o['pad'] ?? 40);
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="' . array_sum($widths) . '" w:type="dxa"/>'
             . (!empty($o['centre']) ? '<w:jc w:val="center"/>' : (!empty($o['droite']) ? '<w:jc w:val="right"/>' : ''))
             . $bord . '<w:tblLayout w:type="fixed"/><w:tblCellMar><w:top w:w="' . $pad . '" w:type="dxa"/><w:left w:w="80" w:type="dxa"/>'
             . '<w:bottom w:w="' . $pad . '" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>';
        foreach ($widths as $w) $xml .= '<w:gridCol w:w="' . (int) $w . '"/>';
        $xml .= '</w:tblGrid>';
        foreach ($lignes as $i => $ligne) {
            $entete = !empty($o['header']) && $i === 0;
            $xml .= '<w:tr>' . ($entete ? '<w:trPr><w:cantSplit/><w:tblHeader/></w:trPr>' : '<w:trPr><w:cantSplit/></w:trPr>');
            $col = 0;
            foreach ($ligne as $c) {
                $cell = is_array($c) && array_key_exists('c', $c) ? $c : ['c' => $c];
                $span = (int) ($cell['span'] ?? 1);
                $w = array_sum(array_slice($widths, $col, $span));
                $fill = $cell['fill'] ?? ($entete ? ($o['fill_header'] ?? 'D9E2F3') : null);
                $align = $cell['align'] ?? ($o['align'][$col] ?? null);
                $tcPr = '<w:tcW w:w="' . $w . '" w:type="dxa"/>' . ($span > 1 ? '<w:gridSpan w:val="' . $span . '"/>' : '')
                      . (!empty($cell['bord_bas']) ? '<w:tcBorders><w:bottom w:val="single" w:sz="6" w:space="0" w:color="000000"/></w:tcBorders>' : '')
                      . ($fill ? '<w:shd w:val="clear" w:color="auto" w:fill="' . $fill . '"/>' : '')
                      . '<w:vAlign w:val="' . ($cell['valign'] ?? 'center') . '"/>';
                $popts = ['after' => 0, 'align' => $align, 'sz' => $cell['sz'] ?? ($o['sz'] ?? null), 'b' => $cell['b'] ?? ($entete ? true : null)];
                $contenu = $cell['c'];
                $paras = '';
                if (is_array($contenu) && isset($contenu['paras'])) {
                    foreach ($contenu['paras'] as $p) $paras .= $this->para($p, $popts);
                } else {
                    $paras = $this->para(is_array($contenu) ? $contenu : (string) $contenu, $popts);
                }
                $xml .= '<w:tc><w:tcPr>' . $tcPr . '</w:tcPr>' . $paras . '</w:tc>';
                $col += $span;
            }
            $xml .= '</w:tr>';
        }
        return $xml . '</w:tbl>' . (!empty($o['sans_espace']) ? '' : '<w:p><w:pPr><w:spacing w:after="0" w:line="120" w:lineRule="exact"/></w:pPr></w:p>');
    }

    private function media(string $octets, float $largeurCm, ?float $hauteurCm): string
    {
        $info = @getimagesizefromstring($octets);
        if (!$info) throw new RuntimeException('Image illisible.');
        $ext = $info[2] === IMAGETYPE_JPEG ? 'jpeg' : 'png';
        $this->nImg++;
        $rid = 'rIdImg' . $this->nImg;
        $nom = 'image' . $this->nImg . '.' . $ext;
        $this->medias[$rid] = [$nom, $octets];
        $cx = (int) round($largeurCm * 360000);
        $cy = (int) round(($hauteurCm ?? $largeurCm * $info[1] / max(1, $info[0])) * 360000);
        $id = 100 + $this->nImg;
        return '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
             . '<wp:docPr id="' . $id . '" name="Image ' . $id . '"/><wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>'
             . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
             . '<pic:pic><pic:nvPicPr><pic:cNvPr id="' . $id . '" name="' . $nom . '"/><pic:cNvPicPr/></pic:nvPicPr>'
             . '<pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
             . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
             . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
    }

    private function document(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><w:body>'
            . implode('', $this->corps) . $this->sectPr() . '</w:body></w:document>';
    }

    private function sectPr(): string
    {
        $m = $this->marges;
        $taille = $this->paysage ? '<w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/>' : '<w:pgSz w:w="11906" w:h="16838"/>';
        return '<w:sectPr>' . ($this->pied !== '' ? '<w:footerReference w:type="default" r:id="rIdPied"/>' : '') . $taille
             . '<w:pgMar w:top="' . $m['h'] . '" w:right="' . $m['d'] . '" w:bottom="' . $m['b'] . '" w:left="' . $m['g']
             . '" w:header="425" w:footer="425" w:gutter="0"/></w:sectPr>';
    }

    private function footer(): string
    {
        $r = fn(string $inner) => '<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="666666"/></w:rPr>' . $inner . '</w:r>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>'
            . $r('<w:t xml:space="preserve">' . self::x($this->pied) . ' — page </w:t>')
            . $r('<w:fldChar w:fldCharType="begin"/>') . $r('<w:instrText xml:space="preserve"> PAGE </w:instrText>')
            . $r('<w:fldChar w:fldCharType="separate"/>') . $r('<w:t>1</w:t>') . $r('<w:fldChar w:fldCharType="end"/>')
            . '</w:p></w:ftr>';
    }

    private function relations(): string
    {
        $r = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
           . '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        if ($this->pied !== '') $r .= '<Relationship Id="rIdPied" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>';
        foreach ($this->medias as $rid => [$nom]) {
            $r .= '<Relationship Id="' . $rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/' . $nom . '"/>';
        }
        return $r . '</Relationships>';
    }

    private function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/><Default Extension="jpeg" ContentType="image/jpeg"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . ($this->pied !== '' ? '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>' : '')
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';
    }

    private function styles(): string
    {
        $f = $this->police;
        $sz = $this->taille * 2;
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="' . $f . '" w:hAnsi="' . $f . '" w:eastAsia="' . $f . '" w:cs="' . $f . '"/>'
            . '<w:sz w:val="' . $sz . '"/><w:szCs w:val="' . $sz . '"/><w:lang w:val="fr-FR"/></w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="60" w:line="252" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Titre1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:keepNext/><w:spacing w:before="240" w:after="120"/><w:outlineLvl w:val="0"/></w:pPr><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="1F4E79"/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Titre2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:keepNext/><w:spacing w:before="200" w:after="80"/><w:outlineLvl w:val="1"/></w:pPr><w:rPr><w:b/><w:sz w:val="24"/><w:color w:val="1F4E79"/></w:rPr></w:style>'
            . '</w:styles>';
    }
}

/** Image PNG d'un QR code à partir de sa matrice (« 0101… » par ligne, lignes séparées par « , »). */
function qr_png_depuis_matrice(string $matrice, int $module = 8, int $marge = 4): ?string
{
    $lignes = array_values(array_filter(explode(',', $matrice), fn($l) => $l !== ''));
    $n = count($lignes);
    if ($n < 21 || $n > 177) return null;
    foreach ($lignes as $l) if (strlen($l) !== $n || !preg_match('/^[01]+$/', $l)) return null;
    $taille = ($n + 2 * $marge) * $module;
    $im = imagecreate($taille, $taille);
    $blanc = imagecolorallocate($im, 255, 255, 255);
    $noir = imagecolorallocate($im, 0, 0, 0);
    imagefill($im, 0, 0, $blanc);
    foreach ($lignes as $y => $l) {
        for ($x = 0; $x < $n; $x++) {
            if ($l[$x] === '1') {
                imagefilledrectangle($im, ($x + $marge) * $module, ($y + $marge) * $module,
                                     ($x + $marge + 1) * $module - 1, ($y + $marge + 1) * $module - 1, $noir);
            }
        }
    }
    ob_start();
    imagepng($im);
    imagedestroy($im);
    return (string) ob_get_clean();
}
