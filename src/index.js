import './style.scss';
const { __, sprintf } = wp.i18n;
const { registerPlugin } = wp.plugins;
const { PluginSidebar, PluginSidebarMoreMenuItem } = wp.editor;
const { PanelBody, Button, TextareaControl, Notice } = wp.components;
const { useState } = wp.element;
const { useSelect, useDispatch } = wp.data;

const SpellCheckerApp = () => {
	const [ correctedText, setCorrectedText ] = useState( '' );
	const [ message, setMessage ] = useState( null );
	const [ copyStatus, setCopyStatus ] = useState( false );

	const { updateBlockAttributes } = useDispatch( 'core/editor' );
	const blocks = useSelect( ( select ) => select( 'core/editor' ).getBlocks(), [] );

	const getPlainText = ( html ) => {
		if ( ! html ) return '';
		const tmp = document.createElement( 'DIV' );
		tmp.innerHTML = html;
		return tmp.textContent || tmp.innerText || '';
	};

	const extractAllText = ( blockList ) => {
		let text = [];
		blockList.forEach( b => {
			const plain = getPlainText( b.attributes.content || '' ).trim();
			if ( plain ) text.push( plain );
			if ( b.innerBlocks && b.innerBlocks.length > 0 ) {
				text = text.concat( extractAllText( b.innerBlocks ) );
			}
		} );
		return text;
	};

	const handleCopyAndGo = ( url, limit = 0 ) => {
		const allTextLines = extractAllText( blocks );
		const allText = allTextLines.join( '\n' );
		
		if ( limit > 0 && allText.length > limit ) {
			alert( sprintf( 
				/* translators: %d: character count */
				__( '현재 글이 %d자입니다. 네이버는 300자까지만 지원하므로, 검사가 끊길 수 있습니다. 긴 글은 부산대 바른한글 또는 바른AI 검사기를 이용해 보세요!', 'namoman-korean-speller' ), 
				allText.length 
			) );
		}

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( allText );
		} else {
			const textArea = document.createElement("textarea");
			textArea.value = allText;
			textArea.style.position = "fixed"; 
			document.body.appendChild(textArea);
			textArea.focus();
			textArea.select();
			try { document.execCommand('copy'); } catch (err) {}
			document.body.removeChild(textArea);
		}
		setCopyStatus( true );
		setTimeout( () => setCopyStatus( false ), 3000 );
		window.open( url, '_blank' );
	};

	const updateBlocksRecursively = ( blockList, state ) => {
		let count = 0;
		blockList.forEach( block => {
			if ( block.attributes && block.attributes.content !== undefined ) {
				if ( state.index < state.lines.length ) {
					updateBlockAttributes( block.clientId, { content: state.lines[ state.index ] } );
					state.index++;
					count++;
				}
			}
			if ( block.innerBlocks && block.innerBlocks.length > 0 ) {
				count += updateBlocksRecursively( block.innerBlocks, state );
			}
		} );
		return count;
	};

	const handleApply = () => {
		if ( ! correctedText.trim() ) {
			alert( __( '교정된 텍스트를 먼저 붙여넣어 주세요.', 'namoman-korean-speller' ) );
			return;
		}

		const correctedLines = correctedText.trim().split(/\n+/).map(l => l.trim());
		const state = { lines: correctedLines, index: 0 };

		if ( confirm( __( '문단 구조를 유지하며 안전하게 업데이트합니다. 계속하시겠습니까?', 'namoman-korean-speller' ) ) ) {
			const updatedCount = updateBlocksRecursively( blocks, state );
			setMessage( { 
				type: 'success', 
				text: sprintf( 
					/* translators: %d: sentence count */
					__( '%d개의 문장이 성공적으로 교정되었습니다.', 'namoman-korean-speller' ), 
					updatedCount 
				) 
			} );
			setCorrectedText( '' );
		}
	};

	return (
		<div className="namoman-korean-speller-sidebar">
			<PanelBody title={ __( '1. 외부 검사기 이동', 'namoman-korean-speller' ) } initialOpen={ true }>
				<p style={{ fontSize: '13px', color: '#64748b', lineHeight: '1.5', marginBottom: '15px' }}>
					{ __( '검사기를 선택하세요. 클릭 시 본문이 전체 복사됩니다.', 'namoman-korean-speller' ) }
				</p>
				
				<div style={{ display: 'flex', flexDirection: 'column', gap: '8px' }}>
					<Button 
						isPrimary 
						style={{ justifyContent: 'center', backgroundColor: '#2563eb', border: 'none', height: '42px', fontWeight: 'bold' }}
						onClick={ () => handleCopyAndGo( 'https://nara-speller.co.kr/speller/' ) }
					>
						{ __( '🚀 부산대 바른한글 검사 (nara-speller)', 'namoman-korean-speller' ) }
					</Button>
					<Button 
						isSecondary 
						style={{ justifyContent: 'center', height: '38px' }}
						onClick={ () => handleCopyAndGo( 'https://bareun.ai/correct' ) }
					>
						{ __( '바른AI 웹 검사 (bareun.ai/correct)', 'namoman-korean-speller' ) }
					</Button>
					<Button 
						isSecondary 
						style={{ justifyContent: 'center', height: '38px' }}
						onClick={ () => handleCopyAndGo( 'https://search.naver.com/search.naver?query=맞춤법검사기', 300 ) }
					>
						{ __( '네이버 검사기 (300자 제한)', 'namoman-korean-speller' ) }
					</Button>
				</div>
				
				{ copyStatus && (
					<Notice status="info" isDismissible={ false } style={{ marginTop: '10px' }}>
						{ __( '본문이 클립보드에 복사되었습니다!', 'namoman-korean-speller' ) }
					</Notice>
				) }
			</PanelBody>

			<PanelBody title={ __( '2. 교정 결과 반영', 'namoman-korean-speller' ) } initialOpen={ true }>
				<p style={{ fontSize: '13px', color: '#64748b', lineHeight: '1.5', marginBottom: '10px' }}>
					{ __( '외부 사이트에서 교정한 결과를 아래에 붙여넣으세요.', 'namoman-korean-speller' ) }
				</p>
				
				<TextareaControl
					label={ __( '교정 결과물', 'namoman-korean-speller' ) }
					value={ correctedText }
					onChange={ ( val ) => setCorrectedText( val ) }
					rows={ 12 }
					placeholder={ __( '여기에 결과물을 붙여넣으세요...', 'namoman-korean-speller' ) }
				/>
				
				<Button 
					isPrimary 
					isDestructive
					style={{ width: '100%', justifyContent: 'center', marginTop: '10px', height: '45px', fontWeight: 'bold' }}
					onClick={ handleApply }
				>
					{ __( '본문에 안전하게 반영하기', 'namoman-korean-speller' ) }
				</Button>

				{ message && (
					<div style={{ marginTop: '15px' }}>
						<Notice status={ message.type } onDismiss={ () => setMessage( null ) }>
							{ message.text }
						</Notice>
					</div>
				) }
			</PanelBody>

			<div style={{ padding: '20px', fontSize: '11px', color: '#94a3b8', textAlign: 'center', lineHeight: '1.4' }}>
				{ __( '* 긴 글은 부산대 바른한글 또는 바른AI 검사기를 추천하며, 반영 시 블록 구조가 완벽하게 유지됩니다.', 'namoman-korean-speller' ) }
			</div>
		</div>
	);
};

registerPlugin( 'namoman-korean-speller', {
	render: () => (
		<>
			<PluginSidebarMoreMenuItem target="namoman-korean-speller-sidebar" icon="editor-spellcheck">
				{ __( 'Namoman Korean Speller', 'namoman-korean-speller' ) }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar name="namoman-korean-speller-sidebar" title={ __( 'Namoman Korean Speller', 'namoman-korean-speller' ) } icon="editor-spellcheck">
				<SpellCheckerApp />
			</PluginSidebar>
		</>
	),
} );
